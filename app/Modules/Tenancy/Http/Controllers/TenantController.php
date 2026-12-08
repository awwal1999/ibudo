<?php

namespace App\Modules\Tenancy\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Admin\Audit\AuditLogger;
use App\Modules\Identity\Enums\InviteStatus;
use App\Modules\Identity\Invites\InviteService;
use App\Modules\Identity\Models\Invite;
use App\Modules\Portfolio\Access\AccessScope;
use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Access\ManagerAudit;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Tenancy\Contracts\TenantPaymentHistory;
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Http\Requests\TenantRequest;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\BusinessDate;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class TenantController extends Controller
{
    public function __construct(
        private readonly CurrentLandlord $current,
        private readonly LandlordAccess $access,
        private readonly ManagerAudit $audit,
        private readonly InviteService $invites,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Tenant::class);

        $scope = $this->scope($request);

        $tenants = Tenant::query()
            ->visibleTo($scope)
            ->orderBy('name')
            ->get()
            ->map(fn (Tenant $tenant) => [
                'id' => $tenant->id,
                'name' => $tenant->name,
                'phone' => $tenant->phone,
                'has_account' => ! $tenant->isOffline(),
            ]);

        return Inertia::render('tenants/index', [
            'tenants' => $tenants,
            'can' => ['create' => $scope->grants(LandlordPermission::TenantsCreate)],
        ]);
    }

    public function create(): Response
    {
        Gate::authorize('create', Tenant::class);

        return Inertia::render('tenants/create');
    }

    public function store(TenantRequest $request): RedirectResponse
    {
        Gate::authorize('create', Tenant::class);

        $user = $this->user($request);
        $tenant = new Tenant($request->validated());
        $tenant->forceFill([
            'landlord_id' => $this->current->get()->id,
            'created_by_user_id' => $user->id,
        ]);
        $tenant->save();

        $this->audit->record($user, 'tenant.created', $tenant, after: $this->auditable($tenant));

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Tenant added.']);

        return to_route('tenants.show', $tenant);
    }

    public function show(Request $request, Tenant $tenant, TenantPaymentHistory $history): Response
    {
        Gate::authorize('view', $tenant);

        $scope = $this->scope($request);

        return Inertia::render('tenants/show', [
            'tenant' => $this->detail($tenant),
            'leases' => Lease::query()
                ->visibleTo($scope)
                ->where('leases.tenant_id', $tenant->id)
                ->with('unit.property')
                ->orderByDesc('starts_on')
                ->get()
                ->map(fn (Lease $lease) => [
                    'id' => $lease->id,
                    'unit_label' => $lease->unit->label,
                    'property_name' => $lease->unit->property->name,
                    'starts_on' => $lease->starts_on->toDateString(),
                    'ends_on' => $lease->ends_on->toDateString(),
                    'terminated_on' => $lease->terminated_on?->toDateString(),
                    'default_last_day' => ($lease->terminated_on ?? $lease->clampToTerm(BusinessDate::today()))->toDateString(),
                    'min_last_day' => BusinessDate::today()->toDateString(),
                    'period_label' => $lease->period->label(),
                    'rent' => $lease->rent,
                    'status' => $lease->status->value,
                    'status_label' => $lease->statusLabel(),
                    'cancelled' => $lease->isCancelled(),
                    'can_end' => $lease->status === LeaseStatus::Active && $lease->terminated_on === null,
                    'can_change_last_day' => $lease->status === LeaseStatus::Active && $lease->terminated_on !== null,
                    'can_manage' => Gate::allows('update', $lease),
                ]),
            'can' => [
                'update' => Gate::allows('update', $tenant),
                'create_lease' => Gate::allows('create', Lease::class),
                'invite' => Gate::allows('invite', $tenant),
            ],
            'invite' => $this->pendingInvite($tenant),
            // Payment behaviour is payment data: the payments list rule (tenants.view is already required here).
            'payment_history' => $scope->grants(LandlordPermission::PaymentsView) ? $history->for($tenant, $scope) : null,
        ]);
    }

    /**
     * @return array{sent_on: string|null, expires_on: string, expired: bool}|null
     */
    private function pendingInvite(Tenant $tenant): ?array
    {
        $invite = Invite::query()
            ->where('target_type', Invite::TARGET_TENANT)
            ->where('target_id', $tenant->id)
            ->whereNull('accepted_at')
            ->whereNull('revoked_at')
            ->latest('updated_at')
            ->first();

        return $invite === null ? null : [
            'sent_on' => $invite->updated_at?->toDateString(),
            'expires_on' => $invite->expires_at->toDateString(),
            'expired' => $invite->status() === InviteStatus::Expired,
        ];
    }

    public function edit(Tenant $tenant): Response
    {
        Gate::authorize('update', $tenant);

        return Inertia::render('tenants/edit', [
            'tenant' => $this->detail($tenant),
            'can' => ['delete' => Gate::allows('delete', $tenant)],
        ]);
    }

    public function update(TenantRequest $request, Tenant $tenant): RedirectResponse
    {
        Gate::authorize('update', $tenant);

        $user = $this->user($request);
        $landlordId = $this->current->get()->id;

        [$tenant, $before] = DB::transaction(function () use ($request, $tenant, $landlordId): array {
            // Lock the row so a concurrent invite cannot slip in between the phone change and the revocation.
            $locked = Tenant::query()->whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            $before = $this->auditable($locked);
            $locked->update($request->validated());

            if ($locked->wasChanged('phone')) {
                // An invite sent to the old number must not let its recipient link to this tenant.
                $open = Invite::query()
                    ->where('target_type', Invite::TARGET_TENANT)
                    ->where('target_id', $locked->id)
                    ->whereNull('accepted_at')
                    ->whereNull('revoked_at')
                    ->get();

                foreach ($open as $invite) {
                    $this->invites->revoke($invite);
                }

                if ($open->isNotEmpty()) {
                    // Audited for owners and managers alike, like the explicit cancel.
                    $this->auditLogger->record('tenant.invite_revoked', $locked, after: [
                        'reason' => 'phone_changed',
                        'invite_ids' => $open->modelKeys(),
                    ], landlordId: $landlordId);
                }
            }

            return [$locked, $before];
        });

        $this->audit->record($user, 'tenant.updated', $tenant, $before, $this->auditable($tenant));

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Tenant updated.']);

        return to_route('tenants.show', $tenant);
    }

    public function destroy(Tenant $tenant): RedirectResponse
    {
        Gate::authorize('delete', $tenant);

        if ($tenant->leases()->exists()) {
            return back()->withErrors(['tenant' => 'This tenant has lease history and cannot be deleted.']);
        }

        try {
            $tenant->delete();
        } catch (Throwable $e) {
            if (! $e instanceof QueryException || $e->getCode() !== '23503') {
                throw $e;
            }

            return back()->withErrors(['tenant' => 'This tenant has lease history and cannot be deleted.']);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Tenant deleted.']);

        return to_route('tenants.index');
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }

    private function scope(Request $request): AccessScope
    {
        return $this->access->forUserOrFail($this->user($request));
    }

    /**
     * @return array{id: int, name: string, phone: string, email: string|null, has_account: bool}
     */
    private function detail(Tenant $tenant): array
    {
        return [
            'id' => $tenant->id,
            'name' => $tenant->name,
            'phone' => $tenant->phone,
            'email' => $tenant->email,
            'has_account' => ! $tenant->isOffline(),
        ];
    }

    /**
     * @return array{name: string, phone: string, email: string|null}
     */
    private function auditable(Tenant $tenant): array
    {
        return ['name' => $tenant->name, 'phone' => $tenant->phone, 'email' => $tenant->email];
    }
}
