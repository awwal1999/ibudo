<?php

namespace App\Modules\Tenancy\Queries;

use App\Modules\Portfolio\Models\Landlord;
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
     * @return array{properties: int, units: int, occupied_units: int, vacant_units: int, tenants: int, offline_tenants: int, active_leases: int, ending_soon: list<array{lease_id: int, tenant_id: int, tenant_name: string, unit_label: string, property_name: string, ends_on: string}>}
     */
    public function for(Landlord $landlord): array
    {
        $id = $landlord->id;
        $today = BusinessDate::today();

        $units = Unit::query()->where('landlord_id', $id)->count();
        $activeLeases = Lease::query()->where('landlord_id', $id)->where('status', LeaseStatus::Active->value);
        // The leases_one_active_per_unit index guarantees one active lease per unit,
        // so the active lease count is also the occupied unit count.
        $activeCount = (clone $activeLeases)->count();

        $endingSoon = array_values((clone $activeLeases)
            ->whereBetween('ends_on', [$today->toDateString(), $today->addDays(self::ENDING_SOON_DAYS)->toDateString()])
            ->with(['tenant', 'unit.property'])
            ->orderBy('ends_on')
            ->limit(10)
            ->get()
            ->map(fn (Lease $lease) => [
                'lease_id' => $lease->id,
                'tenant_id' => $lease->tenant_id,
                'tenant_name' => $lease->tenant->name,
                'unit_label' => $lease->unit->label,
                'property_name' => $lease->unit->property->name,
                'ends_on' => $lease->ends_on->toDateString(),
            ])
            ->all());

        return [
            'properties' => Property::query()->where('landlord_id', $id)->count(),
            'units' => $units,
            'occupied_units' => $activeCount,
            'vacant_units' => $units - $activeCount,
            'tenants' => Tenant::query()->where('landlord_id', $id)->count(),
            'offline_tenants' => Tenant::query()->where('landlord_id', $id)->whereNull('user_id')->count(),
            'active_leases' => $activeCount,
            'ending_soon' => $endingSoon,
        ];
    }
}
