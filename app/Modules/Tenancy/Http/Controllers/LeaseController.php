<?php

namespace App\Modules\Tenancy\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Contracts\UnitOccupancy;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Actions\CreateLease;
use App\Modules\Tenancy\Actions\EndLease;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Exceptions\LeaseOverlapException;
use App\Modules\Tenancy\Http\Requests\LeaseRequest;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use LogicException;

class LeaseController extends Controller
{
    public function __construct(private readonly CurrentLandlord $current) {}

    public function create(Request $request, UnitOccupancy $occupancy): Response
    {
        Gate::authorize('create', Lease::class);

        $landlordId = $this->current->get()->id;

        $unitModels = Unit::query()
            ->where('landlord_id', $landlordId)
            ->with('property')
            ->get()
            ->sortBy(fn (Unit $unit) => $unit->property->name.' '.$unit->label)
            ->values();
        $occupants = $occupancy->occupants($unitModels->map(fn (Unit $unit) => $unit->id)->all());
        $units = $unitModels->map(fn (Unit $unit) => [
            'id' => $unit->id,
            'label' => $unit->property->name.' · '.$unit->label,
            'occupied' => array_key_exists($unit->id, $occupants),
        ]);

        $tenants = Tenant::query()
            ->where('landlord_id', $landlordId)
            ->orderBy('name')
            ->get(['id', 'name', 'phone'])
            ->map(fn (Tenant $tenant) => ['id' => $tenant->id, 'label' => "{$tenant->name} ({$tenant->phone})"]);

        return Inertia::render('leases/create', [
            'units' => $units,
            'tenants' => $tenants,
            'periods' => LeasePeriod::options(),
            'selectedUnitId' => $request->integer('unit_id') ?: null,
            'selectedTenantId' => $request->integer('tenant_id') ?: null,
        ]);
    }

    public function store(LeaseRequest $request, CreateLease $createLease): RedirectResponse
    {
        Gate::authorize('create', Lease::class);

        $landlord = $this->current->get();
        $data = $request->validated();

        $unit = Unit::query()->where('landlord_id', $landlord->id)->whereKey($data['unit_id'])->firstOrFail();
        $tenant = Tenant::query()->where('landlord_id', $landlord->id)->whereKey($data['tenant_id'])->firstOrFail();

        try {
            $createLease->handle(
                $unit,
                $tenant,
                CarbonImmutable::parse($data['starts_on']),
                CarbonImmutable::parse($data['ends_on']),
                LeasePeriod::from($data['period']),
                Money::fromDecimal($data['rent'], $landlord->currency),
            );
        } catch (LeaseOverlapException $e) {
            return back()->withErrors(['starts_on' => $e->getMessage()])->withInput();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Lease created.']);

        return to_route('tenants.show', $tenant);
    }

    public function end(Lease $lease, EndLease $endLease): RedirectResponse
    {
        Gate::authorize('update', $lease);

        try {
            $endLease->handle($lease);
        } catch (LogicException $e) {
            return back()->withErrors(['lease' => $e->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Lease ended.']);

        return back();
    }
}
