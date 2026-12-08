<?php

namespace App\Modules\Tenancy\Queries;

use App\Modules\Portfolio\Contracts\UnitOccupancy;
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Models\Lease;

final class LeaseUnitOccupancy implements UnitOccupancy
{
    public function occupants(array $unitIds): array
    {
        if ($unitIds === []) {
            return [];
        }

        $occupants = [];

        Lease::query()
            ->join('tenants', 'tenants.id', '=', 'leases.tenant_id')
            ->whereIn('leases.unit_id', array_values($unitIds))
            ->where('leases.status', LeaseStatus::Active->value)
            ->get(['leases.unit_id', 'tenants.name as tenant_name'])
            ->each(function (Lease $row) use (&$occupants): void {
                $occupants[(int) $row->unit_id] = (string) $row->getAttribute('tenant_name');
            });

        return $occupants;
    }

    public function activeLeaseIds(array $unitIds): array
    {
        if ($unitIds === []) {
            return [];
        }

        $ids = [];

        Lease::query()
            ->whereIn('unit_id', array_values($unitIds))
            ->where('status', LeaseStatus::Active->value)
            ->get(['id', 'unit_id'])
            ->each(function (Lease $lease) use (&$ids): void {
                $ids[$lease->unit_id] = $lease->id;
            });

        return $ids;
    }

    public function hasLeaseHistory(int $unitId): bool
    {
        return Lease::query()->where('unit_id', $unitId)->exists();
    }
}
