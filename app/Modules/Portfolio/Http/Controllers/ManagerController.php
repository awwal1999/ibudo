<?php

namespace App\Modules\Portfolio\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Admin\Audit\AuditLogger;
use App\Modules\Identity\Enums\InviteStatus;
use App\Modules\Identity\Enums\Role;
use App\Modules\Identity\Invites\InviteService;
use App\Modules\Identity\Models\Invite;
use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\ManagerScope;
use App\Modules\Portfolio\Http\Requests\ManagerAssignmentRequest;
use App\Modules\Portfolio\Http\Requests\ManagerInviteRequest;
use App\Modules\Portfolio\Models\ManagerAssignment;
use App\Modules\Portfolio\Models\Property;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ManagerController extends Controller
{
    public function __construct(
        private readonly CurrentLandlord $current,
        private readonly InviteService $invites,
        private readonly AuditLogger $audit,
    ) {}

    public function index(): Response
    {
        Gate::authorize('viewAny', ManagerAssignment::class);

        $landlordId = $this->current->get()->id;

        $managers = ManagerAssignment::query()
            ->active()
            ->where('landlord_id', $landlordId)
            ->with(['manager', 'properties'])
            ->orderBy('id')
            ->get()
            ->map(fn (ManagerAssignment $assignment) => [
                'id' => $assignment->id,
                'name' => $assignment->manager->name,
                'phone' => $assignment->manager->phone,
                'scope_label' => $assignment->scope->label(),
                'property_names' => $assignment->scope === ManagerScope::Selected
                    ? $assignment->properties->sortBy('name')->pluck('name')->values()->all()
                    : [],
                'permission_labels' => array_map(fn (LandlordPermission $permission) => $permission->label(), $assignment->permissionList()),
            ]);

        $invites = Invite::query()
            ->where('landlord_id', $landlordId)
            ->where('role', Role::Manager->value)
            ->whereNull('accepted_at')
            ->whereNull('revoked_at')
            ->orderByDesc('updated_at')
            ->get()
            ->map(fn (Invite $invite) => [
                'id' => $invite->id,
                'phone' => $invite->phone,
                'scope_label' => ManagerScope::tryFrom((string) ($invite->payload['scope'] ?? ''))?->label() ?? '',
                'sent_on' => $invite->updated_at?->toDateString(),
                'expires_on' => $invite->expires_at->toDateString(),
                'expired' => $invite->status() === InviteStatus::Expired,
            ]);

        return Inertia::render('managers/index', ['managers' => $managers, 'invites' => $invites]);
    }

    public function create(): Response
    {
        Gate::authorize('create', ManagerAssignment::class);

        return Inertia::render('managers/create', $this->formOptions());
    }

    public function store(ManagerInviteRequest $request): RedirectResponse
    {
        Gate::authorize('create', ManagerAssignment::class);

        /** @var User $owner */
        $owner = $request->user();
        $landlord = $this->current->get();
        $phone = (string) $request->validated('phone');
        $email = $request->validated('email');

        if ($phone === $owner->phone) {
            return back()->withErrors(['phone' => 'You cannot invite yourself.'])->withInput();
        }

        $alreadyManager = ManagerAssignment::query()
            ->active()
            ->where('landlord_id', $landlord->id)
            ->whereHas('manager', fn ($query) => $query->where('phone', $phone))
            ->exists();

        if ($alreadyManager) {
            return back()->withErrors(['phone' => 'This person already manages your properties.'])->withInput();
        }

        $access = $request->access();
        $invite = $this->invites->create(
            $owner,
            $landlord->id,
            Role::Manager,
            $phone,
            is_string($email) ? $email : null,
            payload: $access,
        );

        $this->audit->record('manager.invited', $invite, after: ['phone' => $phone, ...$access], landlordId: $landlord->id);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Invite sent by SMS.']);

        return to_route('managers.index');
    }

    public function edit(ManagerAssignment $assignment): Response
    {
        Gate::authorize('update', $assignment);

        return Inertia::render('managers/edit', [
            'manager' => [
                'id' => $assignment->id,
                'name' => $assignment->manager->name,
                'phone' => $assignment->manager->phone,
                ...$this->snapshot($assignment),
            ],
            ...$this->formOptions(),
        ]);
    }

    public function update(ManagerAssignmentRequest $request, ManagerAssignment $assignment): RedirectResponse
    {
        Gate::authorize('update', $assignment);

        $before = $this->snapshot($assignment);
        $access = $request->access();

        DB::transaction(function () use ($assignment, $access): void {
            $assignment->fill(['scope' => $access['scope'], 'permissions' => $access['permissions']])->save();
            $assignment->properties()->sync($access['property_ids']);
        });

        $this->audit->record('manager.updated', $assignment, $before, $this->snapshot($assignment->refresh()), $assignment->landlord_id);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Manager access updated.']);

        return to_route('managers.index');
    }

    public function destroy(ManagerAssignment $assignment): RedirectResponse
    {
        Gate::authorize('delete', $assignment);

        $before = $this->snapshot($assignment);
        $assignment->forceFill(['revoked_at' => now()])->save();

        $this->audit->record('manager.revoked', $assignment, $before, ['revoked_at' => $assignment->revoked_at?->toIso8601String()], $assignment->landlord_id);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Manager access removed.']);

        return to_route('managers.index');
    }

    /**
     * @return array{scope: string, property_ids: list<int>, permissions: list<string>}
     */
    private function snapshot(ManagerAssignment $assignment): array
    {
        return [
            'scope' => $assignment->scope->value,
            'property_ids' => array_values($assignment->properties()
                ->orderBy('properties.id')
                ->pluck('properties.id')
                ->map(fn ($id) => (int) $id)
                ->all()),
            'permissions' => array_map(fn (LandlordPermission $permission) => $permission->value, $assignment->permissionList()),
        ];
    }

    /**
     * @return array{properties: list<array{id: int, name: string}>, permissions: list<array{value: string, label: string}>, scopes: list<array{value: string, label: string}>}
     */
    private function formOptions(): array
    {
        return [
            'properties' => array_values(Property::query()
                ->where('landlord_id', $this->current->get()->id)
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (Property $property) => ['id' => $property->id, 'name' => $property->name])
                ->all()),
            'permissions' => LandlordPermission::options(),
            'scopes' => ManagerScope::options(),
        ];
    }
}
