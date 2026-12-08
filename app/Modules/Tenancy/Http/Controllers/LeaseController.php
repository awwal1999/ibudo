<?php

namespace App\Modules\Tenancy\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Portfolio\Access\AccessScope;
use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Access\ManagerAudit;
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
    public function __construct(
        private readonly CurrentLandlord $current,
        private readonly LandlordAccess $access,
        private readonly ManagerAudit $audit,
    ) {}

    public function create(Request $request, UnitOccupancy $occupancy): Response
    {
        Gate::authorize('create', Lease::class);

        $scope = $this->scope($request);

        $unitModels = Unit::query()
            ->visibleTo($scope)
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
            ->visibleTo($scope)
            ->orderBy('name')
            ->get(['tenants.id', 'tenants.name', 'tenants.phone'])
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

        $scope = $this->scope($request);
        $landlord = $this->current->get();
        $data = $request->validated();

        $unit = Unit::query()->visibleTo($scope)->whereKey($data['unit_id'])->firstOrFail();
        $tenant = Tenant::query()->visibleTo($scope)->whereKey($data['tenant_id'])->firstOrFail();

        try {
            $lease = $createLease->handle(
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

        $this->audit->record($this->user($request), 'lease.created', $lease, after: [
            'unit_id' => $unit->id,
            'tenant_id' => $tenant->id,
            'starts_on' => $lease->starts_on->toDateString(),
            'ends_on' => $lease->ends_on->toDateString(),
            'period' => $lease->period->value,
            'rent_amount' => $lease->rent->amount,
            'currency' => $lease->rent->currency,
        ]);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Lease created.']);

        return to_route('tenants.show', $tenant);
    }

    public function end(Request $request, Lease $lease, EndLease $endLease): RedirectResponse
    {
        Gate::authorize('update', $lease);

        $before = ['status' => $lease->status->value];

        try {
            $endLease->handle($lease);
        } catch (LogicException $e) {
            return back()->withErrors(['lease' => $e->getMessage()]);
        }

        $this->audit->record($this->user($request), 'lease.ended', $lease, $before, ['status' => $lease->status->value]);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Lease ended.']);

        return back();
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
}
