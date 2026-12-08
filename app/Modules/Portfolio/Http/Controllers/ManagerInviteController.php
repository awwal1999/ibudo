<?php

namespace App\Modules\Portfolio\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Admin\Audit\AuditLogger;
use App\Modules\Identity\Enums\Role;
use App\Modules\Identity\Invites\InviteService;
use App\Modules\Identity\Models\Invite;
use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Models\ManagerAssignment;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

class ManagerInviteController extends Controller
{
    public function __construct(
        private readonly CurrentLandlord $current,
        private readonly InviteService $invites,
        private readonly AuditLogger $audit,
    ) {}

    public function resend(Invite $invite): RedirectResponse
    {
        Gate::authorize('create', ManagerAssignment::class);
        $this->ensureOpenManagerInvite($invite);

        $this->invites->resend($invite);
        $this->audit->record('manager.invite_resent', $invite, landlordId: $invite->landlord_id);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Invite sent again.']);

        return to_route('managers.index');
    }

    public function destroy(Invite $invite): RedirectResponse
    {
        Gate::authorize('create', ManagerAssignment::class);
        $this->ensureOpenManagerInvite($invite);

        $this->invites->revoke($invite);
        $this->audit->record('manager.invite_revoked', $invite, landlordId: $invite->landlord_id);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Invite cancelled.']);

        return to_route('managers.index');
    }

    private function ensureOpenManagerInvite(Invite $invite): void
    {
        abort_unless(
            $invite->landlord_id === $this->current->get()->id
                && $invite->role === Role::Manager
                && $invite->accepted_at === null
                && $invite->revoked_at === null,
            404,
        );
    }
}
