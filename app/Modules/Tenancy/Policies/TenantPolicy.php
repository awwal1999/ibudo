<?php

namespace App\Modules\Tenancy\Policies;

use App\Models\User;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Tenancy\Models\Tenant;

class TenantPolicy
{
    public function __construct(private readonly LandlordAccess $access) {}

    public function viewAny(User $user): bool
    {
        return $this->grants($user, LandlordPermission::TenantsView);
    }

    public function create(User $user): bool
    {
        return $this->grants($user, LandlordPermission::TenantsCreate);
    }

    public function view(User $user, Tenant $tenant): bool
    {
        return $this->grantsOn($user, $tenant, LandlordPermission::TenantsView);
    }

    /**
     * Editing a tenant means seeing it, so tenants.view is required too (defense in depth: the manager
     * form enforces the dependency, but stored permissions are not re-validated).
     */
    public function update(User $user, Tenant $tenant): bool
    {
        return $this->grants($user, LandlordPermission::TenantsView)
            && $this->grantsOn($user, $tenant, LandlordPermission::TenantsEdit);
    }

    public function delete(User $user, Tenant $tenant): bool
    {
        return $this->access->isOwner($user, $tenant->landlord_id);
    }

    /**
     * Send (or re-send / cancel) an invite to link an offline tenant to an Ibudo account.
     */
    public function invite(User $user, Tenant $tenant): bool
    {
        return $tenant->isOffline() && $this->update($user, $tenant);
    }

    private function grants(User $user, LandlordPermission $permission): bool
    {
        return $this->access->forUser($user)?->grants($permission) ?? false;
    }

    private function grantsOn(User $user, Tenant $tenant, LandlordPermission $permission): bool
    {
        $scope = $this->access->forUser($user);

        return $scope !== null && $scope->grants($permission) && $tenant->isVisibleTo($scope);
    }
}
