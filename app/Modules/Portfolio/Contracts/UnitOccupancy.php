<?php

namespace App\Modules\Portfolio\Contracts;

/**
 * Lease facts Portfolio needs without depending on the Tenancy module.
 * The Tenancy module binds the implementation (LeaseUnitOccupancy).
 */
interface UnitOccupancy
{
    /**
     * Current occupant name for each occupied unit among $unitIds.
     *
     * @param  array<int, int>  $unitIds
     * @return array<int, string> unit id => tenant name
     */
    public function occupants(array $unitIds): array;

    /**
     * Active lease id for each occupied unit among $unitIds.
     *
     * @param  array<int, int>  $unitIds
     * @return array<int, int> unit id => lease id
     */
    public function activeLeaseIds(array $unitIds): array;

    public function hasLeaseHistory(int $unitId): bool;
}
