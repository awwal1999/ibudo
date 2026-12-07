<?php

namespace App\Modules\Tenancy\Policies;

use App\Models\User;
use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Tenancy\Models\Tenant;

class TenantPolicy
{
    public function __construct(
        private readonly LandlordAccess $access,
        private readonly CurrentLandlord $current,
    ) {}

    public function viewAny(User $user): bool
    {
        $id = $this->current->id();

        return $id !== null && $this->access->allows($user, $id, LandlordPermission::TenantsView);
    }

    public function create(User $user): bool
    {
        $id = $this->current->id();

        return $id !== null && $this->access->allows($user, $id, LandlordPermission::TenantsCreate);
    }

    public function view(User $user, Tenant $tenant): bool
    {
        return $this->access->allows($user, $tenant->landlord_id, LandlordPermission::TenantsView);
    }

    public function update(User $user, Tenant $tenant): bool
    {
        return $this->access->allows($user, $tenant->landlord_id, LandlordPermission::TenantsEdit);
    }

    public function delete(User $user, Tenant $tenant): bool
    {
        return $this->access->isOwner($user, $tenant->landlord_id);
    }
}
