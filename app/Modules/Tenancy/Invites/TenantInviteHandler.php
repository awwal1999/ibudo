<?php

namespace App\Modules\Tenancy\Invites;

use App\Models\User;
use App\Modules\Admin\Audit\AuditLogger;
use App\Modules\Identity\Contracts\InviteHandler;
use App\Modules\Identity\Invites\InviteUnavailableException;
use App\Modules\Identity\Models\Invite;
use App\Modules\Portfolio\Models\Landlord;
use App\Modules\Tenancy\Models\Tenant;

final class TenantInviteHandler implements InviteHandler
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function describe(Invite $invite): string
    {
        $name = Landlord::query()->whereKey($invite->landlord_id)->value('display_name');

        return 'see your tenancy with '.(is_string($name) ? $name : 'your landlord');
    }

    public function accept(Invite $invite, User $user): void
    {
        $tenant = $invite->target_type === Invite::TARGET_TENANT && $invite->target_id !== null
            ? Tenant::query()
                ->whereKey($invite->target_id)
                ->where('landlord_id', $invite->landlord_id)
                ->lockForUpdate()
                ->first()
            : null;

        if ($tenant === null || $tenant->phone !== $invite->phone) {
            // The tenant's phone was corrected after the invite went out: the old recipient must not link.
            throw new InviteUnavailableException('This invite is no longer valid.');
        }

        if ($tenant->user_id === $user->id) {
            return;
        }

        if ($tenant->user_id !== null) {
            throw new InviteUnavailableException('This tenant record is already linked to another account.');
        }

        $linkedElsewhere = Tenant::query()
            ->where('landlord_id', $invite->landlord_id)
            ->where('user_id', $user->id)
            ->exists();

        if ($linkedElsewhere) {
            throw new InviteUnavailableException('Your account is already linked to another tenant record for this landlord.');
        }

        $tenant->forceFill(['user_id' => $user->id])->save();

        $this->audit->record('tenant.linked', $tenant, after: [
            'user_id' => $user->id,
            'invite_id' => $invite->id,
        ], landlordId: $invite->landlord_id);
    }
}
