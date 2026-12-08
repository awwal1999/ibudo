<?php

namespace App\Modules\Tenancy\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Admin\Audit\AuditLogger;
use App\Modules\Portfolio\Access\AccessScope;
use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Access\ManagerAudit;
use App\Modules\Portfolio\Contracts\UnitOccupancy;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Actions\CreateLease;
use App\Modules\Tenancy\Actions\EndLease;
use App\Modules\Tenancy\Data\LateFeeSettings;
use App\Modules\Tenancy\Enums\BillingStart;
use App\Modules\Tenancy\Enums\LateFeeType;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Exceptions\BillingStartNotAllowedException;
use App\Modules\Tenancy\Exceptions\LeaseOverlapException;
use App\Modules\Tenancy\Exceptions\PeriodOutOfRangeException;
use App\Modules\Tenancy\Http\Requests\EndLeaseRequest;
use App\Modules\Tenancy\Http\Requests\LeaseRequest;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\BusinessDate;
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
            'billingStarts' => BillingStart::options(),
            'lateFeeTypes' => LateFeeType::options(),
            'canSetLateFee' => $scope->grants(LandlordPermission::ChargesManage),
            'today' => BusinessDate::today()->toDateString(),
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
                $request->enum('billing_start', BillingStart::class) ?? BillingStart::LeaseStart,
                LateFeeSettings::fromInput($data, $landlord->currency),
            );
        } catch (LeaseOverlapException $e) {
            return back()->withErrors(['starts_on' => $e->getMessage()])->withInput();
        } catch (BillingStartNotAllowedException $e) {
            return back()->withErrors(['billing_start' => $e->getMessage()])->withInput();
        } catch (PeriodOutOfRangeException $e) {
            return back()->withErrors(['ends_on' => $e->getMessage()])->withInput();
        }

        $this->audit->record($this->user($request), 'lease.created', $lease, after: [
            'unit_id' => $unit->id,
            'tenant_id' => $tenant->id,
            'starts_on' => $lease->starts_on->toDateString(),
            'ends_on' => $lease->ends_on->toDateString(),
            'billing_starts_on' => $lease->billing_starts_on->toDateString(),
            'period' => $lease->period->value,
            'rent_amount' => $lease->rent->amount,
            'currency' => $lease->rent->currency,
            'late_fee' => $lease->lateFee()->toAudit(),
        ]);

        if ($lease->lateFee()->isOn()) {
            app(AuditLogger::class)->record('lease.late_fee_changed', $lease, LateFeeSettings::none()->toAudit(), $lease->lateFee()->toAudit(), $lease->landlord_id);
        }

        if ($lease->billing_starts_on->toDateString() > $lease->ends_on->toDateString()) {
            Inertia::flash('toast', ['type' => 'info', 'message' => 'Lease added. Nothing left to bill on it.']);
        } else {
            Inertia::flash('toast', ['type' => 'success', 'message' => 'Lease created.']);
        }

        return to_route('tenants.show', $tenant);
    }

    public function end(EndLeaseRequest $request, Lease $lease, EndLease $endLease): RedirectResponse
    {
        Gate::authorize('update', $lease);

        try {
            $change = $endLease->handle($lease, $request->lastDay());
        } catch (LeaseOverlapException $e) {
            return back()->withErrors(['lease' => $e->getMessage()]);
        } catch (LogicException $e) {
            return back()->withErrors(['lease' => $e->getMessage()]);
        }

        if (! $change->changed()) {
            Inertia::flash('toast', ['type' => 'info', 'message' => 'Nothing changed.']);

            return back();
        }

        $after = ['status' => $change->statusAfter->value, 'terminated_on' => $change->lastDayAfter];
        $before = $change->lastDayBefore === null
            ? ['status' => $change->statusBefore->value]
            : ['status' => $change->statusBefore->value, 'terminated_on' => $change->lastDayBefore];

        $this->audit->record($this->user($request), $change->auditAction(), $lease, $before, $after);

        Inertia::flash('toast', ['type' => 'success', 'message' => match (true) {
            $change->lastDayAfter === null => 'Last day removed. The lease runs to its end date.',
            $change->statusAfter === LeaseStatus::Ended => 'Lease ended.',
            default => "Last day set. The lease ends after {$change->lastDayAfter}.",
        }]);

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
