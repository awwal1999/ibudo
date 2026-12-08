<?php

namespace App\Modules\Tenancy\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Admin\Audit\AuditLogger;
use App\Modules\Identity\Enums\Role;
use App\Modules\Identity\Invites\InviteService;
use App\Modules\Identity\Models\Invite;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use InvalidArgumentException;

/**
 * Tenant invites are audited for owners and managers alike (AuditLogger, not ManagerAudit).
 */
class TenantInviteController extends Controller
{
    public function __construct(
        private readonly InviteService $invites,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Send the invite, or re-issue it (every earlier link for this tenant stops working).
     */
    public function store(Request $request, Tenant $tenant): RedirectResponse
    {
        Gate::authorize('invite', $tenant);

        /** @var User $user */
        $user = $request->user();

        try {
            $invite = $this->invites->create(
                $user,
                $tenant->landlord_id,
                Role::Tenant,
                $tenant->phone,
                $tenant->email,
                Invite::TARGET_TENANT,
                $tenant->id,
            );
        } catch (InvalidArgumentException) {
            // Records saved before phone normalisation may hold a number that is not E.164.
            return back()->withErrors(['phone' => "This tenant's phone number is not valid. Edit the tenant to correct it, then send the invite."]);
        }

        $this->audit->record('tenant.invited', $tenant, after: [
            'invite_id' => $invite->id,
            'phone' => $tenant->phone,
        ], landlordId: $tenant->landlord_id);

        Inertia::flash('toast', ['type' => 'success', 'message' => "Invite sent to {$tenant->phone}."]);

        return to_route('tenants.show', $tenant);
    }

    public function destroy(Tenant $tenant): RedirectResponse
    {
        Gate::authorize('invite', $tenant);

        $open = Invite::query()
            ->where('target_type', Invite::TARGET_TENANT)
            ->where('target_id', $tenant->id)
            ->whereNull('accepted_at')
            ->whereNull('revoked_at')
            ->get();

        if ($open->isEmpty()) {
            Inertia::flash('toast', ['type' => 'info', 'message' => 'No open invite.']);

            return to_route('tenants.show', $tenant);
        }

        foreach ($open as $invite) {
            $this->invites->revoke($invite);
        }

        $this->audit->record('tenant.invite_revoked', $tenant, after: [
            'invite_ids' => $open->modelKeys(),
        ], landlordId: $tenant->landlord_id);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Invite cancelled.']);

        return to_route('tenants.show', $tenant);
    }
}
