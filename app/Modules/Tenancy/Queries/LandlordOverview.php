<?php

namespace App\Modules\Tenancy\Queries;

use App\Modules\Portfolio\Access\AccessScope;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\BusinessDate;

final class LandlordOverview
{
    public const ENDING_SOON_DAYS = 60;

    /**
     * Portfolio figures limited to what the scope can see. Tenant figures need tenants.view.
     *
     * @return array{properties: int, units: int, occupied_units: int, vacant_units: int, tenants: int, offline_tenants: int, active_leases: int, can_view_tenants: bool, ending_soon: list<array{lease_id: int, tenant_id: int, tenant_name: string, unit_label: string, property_name: string, ends_on: string}>}
     */
    public function for(AccessScope $scope): array
    {
        $today = BusinessDate::today();
        $canViewTenants = $scope->grants(LandlordPermission::TenantsView);

        $units = Unit::query()->visibleTo($scope)->count();
        $activeLeases = Lease::query()->visibleTo($scope)->where('leases.status', LeaseStatus::Active->value);
        // The leases_one_active_per_unit index guarantees one active lease per unit,
        // so the active lease count is also the occupied unit count.
        $activeCount = (clone $activeLeases)->count();

        $endingSoon = ! $canViewTenants ? [] : array_values((clone $activeLeases)
            ->whereRaw('coalesce(leases.terminated_on, leases.ends_on) between ? and ?', [$today->toDateString(), $today->addDays(self::ENDING_SOON_DAYS)->toDateString()])
            ->with(['tenant', 'unit.property'])
            ->orderByRaw('coalesce(leases.terminated_on, leases.ends_on)')
            ->limit(10)
            ->get()
            ->map(fn (Lease $lease) => [
                'lease_id' => $lease->id,
                'tenant_id' => $lease->tenant_id,
                'tenant_name' => $lease->tenant->name,
                'unit_label' => $lease->unit->label,
                'property_name' => $lease->unit->property->name,
                'ends_on' => $lease->lastDay()->toDateString(),
            ])
            ->all());

        return [
            'properties' => Property::query()->visibleTo($scope)->count(),
            'units' => $units,
            'occupied_units' => $activeCount,
            'vacant_units' => $units - $activeCount,
            'tenants' => $canViewTenants ? Tenant::query()->visibleTo($scope)->count() : 0,
            'offline_tenants' => $canViewTenants ? Tenant::query()->visibleTo($scope)->whereNull('tenants.user_id')->count() : 0,
            'active_leases' => $activeCount,
            'can_view_tenants' => $canViewTenants,
            'ending_soon' => $endingSoon,
        ];
    }
}
