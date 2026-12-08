<?php

namespace App\Modules\Tenancy\Contracts;

use App\Modules\Portfolio\Access\AccessScope;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Money;

/**
 * A tenant's payment behaviour, without Tenancy depending on the module that records it. Payments binds the
 * implementation; the default (NoPaymentHistory) returns null.
 */
interface TenantPaymentHistory
{
    /**
     * Events on leases $scope can see; reversed events are left out.
     *
     * @return array{on_time: int, late: int, average_days_late: string|null, events: list<array{id: int, kind: string, kind_label: string, days_late: int, amount: Money, occurred_on: string, lease_id: int, unit_label: string, property_name: string}>}|null
     */
    public function for(Tenant $tenant, AccessScope $scope): ?array;
}
