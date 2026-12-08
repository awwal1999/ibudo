<?php

namespace App\Modules\Tenancy\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Http\Requests\TenantRequest;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class TenantController extends Controller
{
    public function __construct(private readonly CurrentLandlord $current) {}

    public function index(): Response
    {
        Gate::authorize('viewAny', Tenant::class);

        $tenants = Tenant::query()
            ->where('landlord_id', $this->current->get()->id)
            ->orderBy('name')
            ->get()
            ->map(fn (Tenant $tenant) => [
                'id' => $tenant->id,
                'name' => $tenant->name,
                'phone' => $tenant->phone,
                'has_account' => ! $tenant->isOffline(),
            ]);

        return Inertia::render('tenants/index', ['tenants' => $tenants]);
    }

    public function create(): Response
    {
        Gate::authorize('create', Tenant::class);

        return Inertia::render('tenants/create');
    }

    public function store(TenantRequest $request): RedirectResponse
    {
        Gate::authorize('create', Tenant::class);

        $tenant = new Tenant($request->validated());
        $tenant->landlord_id = $this->current->get()->id;
        $tenant->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Tenant added.']);

        return to_route('tenants.show', $tenant);
    }

    public function show(Tenant $tenant): Response
    {
        Gate::authorize('view', $tenant);

        return Inertia::render('tenants/show', [
            'tenant' => $this->detail($tenant),
            'leases' => $tenant->leases()
                ->with('unit.property')
                ->orderByDesc('starts_on')
                ->get()
                ->map(fn (Lease $lease) => [
                    'id' => $lease->id,
                    'unit_label' => $lease->unit->label,
                    'property_name' => $lease->unit->property->name,
                    'starts_on' => $lease->starts_on->toDateString(),
                    'ends_on' => $lease->ends_on->toDateString(),
                    'period_label' => $lease->period->label(),
                    'rent' => $lease->rent,
                    'status' => $lease->status->value,
                    'status_label' => $lease->status->label(),
                    'can_end' => $lease->status !== LeaseStatus::Ended,
                ]),
        ]);
    }

    public function edit(Tenant $tenant): Response
    {
        Gate::authorize('update', $tenant);

        return Inertia::render('tenants/edit', ['tenant' => $this->detail($tenant)]);
    }

    public function update(TenantRequest $request, Tenant $tenant): RedirectResponse
    {
        Gate::authorize('update', $tenant);

        $tenant->update($request->validated());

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
}
