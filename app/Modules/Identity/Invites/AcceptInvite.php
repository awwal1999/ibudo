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
    public function handle(Invite $invite, User $user): Invite
    {
        return DB::transaction(function () use ($invite, $user): Invite {
            $locked = Invite::query()->whereKey($invite->id)->lockForUpdate()->firstOrFail();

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
