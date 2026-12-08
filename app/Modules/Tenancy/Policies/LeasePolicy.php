<?php

namespace App\Modules\Tenancy\Policies;

use App\Models\User;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Tenancy\Models\Lease;

class LeasePolicy
{
    public function __construct(private readonly LandlordAccess $access) {}

    /**
     * Choosing a tenant for a lease means seeing tenants, so tenants.view is required too.
     */
    public function create(User $user): bool
    {
        $scope = $this->access->forUser($user);

        return $scope !== null
            && $scope->grants(LandlordPermission::TenantsView)
            && $scope->grants(LandlordPermission::LeasesManage);
    }

    /**
     * Managing a lease shows its tenant, so tenants.view is required too.
     */
    public function update(User $user, Lease $lease): bool
    {
        $scope = $this->access->forUser($user);

        return $scope !== null
            && $scope->grants(LandlordPermission::TenantsView)
            && $scope->grants(LandlordPermission::LeasesManage)
            && $scope->includes($lease->landlord_id, $lease->unit->property_id);
    }

    /**
     * The lease account page shows the tenant, so tenants.view is required.
     */
    public function view(User $user, Lease $lease): bool
    {
        $scope = $this->access->forUser($user);

        return $scope !== null
            && $scope->grants(LandlordPermission::TenantsView)
            && $scope->includes($lease->landlord_id, $lease->unit->property_id);
    }

    /**
     * Cancelling voids the lease's invoices, so it needs the charge power (void) on top of the lease power.
     */
    public function cancel(User $user, Lease $lease): bool
    {
        $scope = $this->access->forUser($user);

        return $scope !== null
            && $scope->grants(LandlordPermission::TenantsView)
            && $scope->grants(LandlordPermission::LeasesManage)
            && $scope->grants(LandlordPermission::ChargesManage)
            && $scope->includes($lease->landlord_id, $lease->unit->property_id);
    }

    /**
     * Late fees are charges on the lease: the lease power plus the charge power (pending Margaret, decision 2).
     * A cancelled lease has nothing left to charge.
     */
    public function manageLateFee(User $user, Lease $lease): bool
    {
        $scope = $this->access->forUser($user);

        return ! $lease->isCancelled()
            && $scope !== null
            && $scope->grants(LandlordPermission::TenantsView)
            && $scope->grants(LandlordPermission::LeasesManage)
            && $scope->grants(LandlordPermission::ChargesManage)
            && $scope->includes($lease->landlord_id, $lease->unit->property_id);
    }
}
