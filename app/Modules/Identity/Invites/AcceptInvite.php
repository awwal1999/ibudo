<?php

namespace App\Modules\Identity\Invites;

use App\Models\User;
use App\Modules\Identity\Enums\InviteStatus;
use App\Modules\Identity\Models\Invite;
use Illuminate\Support\Facades\DB;

final class AcceptInvite
{
    public function __construct(private readonly InviteHandlers $handlers) {}

    /**
     * @throws InviteUnavailableException
     * @throws InvitePhoneMismatchException
     */
    public function handle(Invite $invite, string $token, User $user): Invite
    {
        try {
            return $this->accept($invite, $token, $user);
        } catch (\Throwable $e) {
            // The transaction rolled back; drop any role state cached on the passed model.
            $user->unsetRelation('roles');
            $user->forgetCachedPermissions();

            throw $e;
        }
    }

    private function accept(Invite $invite, string $token, User $user): Invite
    {
        return DB::transaction(function () use ($invite, $token, $user): Invite {
            $locked = Invite::query()->whereKey($invite->id)->lockForUpdate()->firstOrFail();

            if (! hash_equals($locked->token_hash, Invite::hashToken($token))) {
                throw InviteUnavailableException::forStatus(InviteStatus::Pending);
            }

            if ($locked->accepted_at !== null) {
                if ($locked->accepted_user_id === $user->id) {
                    return $locked;
                }

                throw InviteUnavailableException::forStatus(InviteStatus::Accepted);
            }

            if (! $user->hasVerifiedPhone() || $user->phone !== $locked->phone) {
                throw new InvitePhoneMismatchException;
            }

            $status = $locked->status();
            if ($status !== InviteStatus::Pending) {
                throw InviteUnavailableException::forStatus($status);
            }

            if (! $locked->role->isInvitable()) {
                throw InviteUnavailableException::forStatus(InviteStatus::Pending);
            }

            if (! $user->hasRole($locked->role->value)) {
                $user->assignRole($locked->role->value);
            }

            $this->handlers->for($locked->role)->accept($locked, $user);

            $locked->forceFill(['accepted_at' => now(), 'accepted_user_id' => $user->id])->save();

            return $locked;
        });
    }
}
