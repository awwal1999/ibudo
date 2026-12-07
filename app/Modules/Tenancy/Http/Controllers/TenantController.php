<?php

namespace App\Modules\Tenancy\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Tenancy\Http\Requests\TenantRequest;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class TenantController extends Controller
{
    public function __construct(private readonly CurrentLandlord $current) {}

    public function index(): Response
    {
        Gate::authorize('viewAny', Tenant::class);

        $tenants = Tenant::query()
            ->where('landlord_id', $this->current->id())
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

        return Inertia::render('tenants/show', ['tenant' => $this->detail($tenant)]);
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

        $tenant->delete();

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
