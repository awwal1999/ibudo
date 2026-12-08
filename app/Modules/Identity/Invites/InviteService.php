<?php

namespace App\Modules\Identity\Invites;

use App\Models\User;
use App\Modules\Identity\Contracts\SmsProvider;
use App\Modules\Identity\Enums\Role;
use App\Modules\Identity\Models\Invite;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

final class InviteService
{
    public const TTL_DAYS = 7;

    public const TOKEN_LENGTH = 48;

    public function __construct(
        private readonly SmsProvider $sms,
        private readonly InviteHandlers $handlers,
    ) {}

    /**
     * Issue a new invite and send its link by SMS. Open invites it supersedes are revoked first, so only
     * the newest link works: for a target (e.g. a tenant record) every open invite to that target whatever
     * phone it went to (the phone may have been corrected); without a target, open invites to the same phone.
     *
     * @param  array<string, mixed>  $payload
     */
    public function create(
        User $inviter,
        int $landlordId,
        Role $role,
        string $phone,
        ?string $email = null,
        ?string $targetType = null,
        ?int $targetId = null,
        array $payload = [],
    ): Invite {
        if (! $role->isInvitable()) {
            throw new InvalidArgumentException("Role [{$role->value}] cannot be invited.");
        }

        if (preg_match('/^\+[1-9]\d{7,14}\z/', $phone) !== 1) {
            throw new InvalidArgumentException('Phone must be in E.164 format.');
        }

        // Fail fast: resolve the handler before anything is written or revoked.
        $this->handlers->for($role);

        $token = Str::random(self::TOKEN_LENGTH);

        $invite = DB::transaction(function () use ($inviter, $landlordId, $role, $phone, $email, $targetType, $targetId, $payload, $token): Invite {
            Invite::query()
                ->where('landlord_id', $landlordId)
                ->where('role', $role->value)
                ->when(
                    $targetType !== null,
                    fn ($query) => $query->where('target_type', $targetType)->where('target_id', $targetId),
                    fn ($query) => $query->whereNull('target_type')->where('phone', $phone),
                )
                ->whereNull('accepted_at')
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now()]);

            $invite = new Invite;
            $invite->forceFill([
                'inviter_user_id' => $inviter->id,
                'landlord_id' => $landlordId,
                'phone' => $phone,
                'email' => $email,
                'role' => $role,
                'target_type' => $targetType,
                'target_id' => $targetId,
                'payload' => $payload,
                'token_hash' => Invite::hashToken($token),
                'expires_at' => now()->addDays(self::TTL_DAYS),
            ])->save();

            return $invite;
        });

        $this->deliver($invite, $token);

        return $invite;
    }

    /**
     * Rotate the token (the old link stops working), restart the 7-day window and send the SMS again.
     */
    public function resend(Invite $invite): Invite
    {
        $token = Str::random(self::TOKEN_LENGTH);

        DB::transaction(function () use ($invite, $token): void {
            $locked = Invite::query()->whereKey($invite->id)->lockForUpdate()->firstOrFail();

            if ($locked->accepted_at !== null || $locked->revoked_at !== null) {
                throw new LogicException('Only open invites can be resent.');
            }

            $locked->forceFill([
                'token_hash' => Invite::hashToken($token),
                'expires_at' => now()->addDays(self::TTL_DAYS),
            ])->save();

            $invite->setRawAttributes($locked->getAttributes(), true);
        });

        $this->deliver($invite, $token);

        return $invite;
    }

    public function revoke(Invite $invite): void
    {
        Invite::query()
            ->whereKey($invite->id)
            ->whereNull('accepted_at')
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);

        $invite->refresh();
    }

    public function findByToken(string $token): ?Invite
    {
        if ($token === '' || strlen($token) > 128) {
            return null;
        }

        return Invite::query()->where('token_hash', Invite::hashToken($token))->first();
    }

    private function deliver(Invite $invite, string $token): void
    {
        $description = $this->handlers->for($invite->role)->describe($invite);
        $url = url('/invites/'.$token);

        $this->sms->send(
            $invite->phone,
            "{$invite->inviter->name} invited you to {$description} on Ibudo. Open {$url} within ".self::TTL_DAYS.' days.',
        );
    }
}
