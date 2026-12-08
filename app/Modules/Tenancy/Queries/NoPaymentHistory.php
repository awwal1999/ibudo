<?php

namespace App\Modules\Tenancy\Queries;

use App\Modules\Portfolio\Access\AccessScope;
use App\Modules\Tenancy\Contracts\TenantPaymentHistory;
use App\Modules\Tenancy\Models\Tenant;

/**
 * Default when no module records payment history.
 */
final class NoPaymentHistory implements TenantPaymentHistory
{
    public function for(Tenant $tenant, AccessScope $scope): ?array
    {
        return null;
    }
}
