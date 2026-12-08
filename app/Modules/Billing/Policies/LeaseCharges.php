<?php

namespace App\Modules\Billing\Policies;

use App\Models\User;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Tenancy\Models\Lease;

/**
 * Shared rule: charges on a lease need tenants.view and charges.manage on the lease's property.
 */
final class LeaseCharges
{
    public function __construct(private readonly LandlordAccess $access) {}

    public function allowed(User $user, Lease $lease): bool
    {
        $propertyId = $lease->unit->property_id;

        return $this->access->allows($user, $lease->landlord_id, LandlordPermission::TenantsView, $propertyId)
            && $this->access->allows($user, $lease->landlord_id, LandlordPermission::ChargesManage, $propertyId);
    }
}
