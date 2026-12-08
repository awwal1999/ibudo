<?php

namespace App\Modules\Tenancy\Policies;

use App\Models\User;
use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Tenancy\Models\Lease;

class LeasePolicy
{
    public function __construct(
        private readonly LandlordAccess $access,
        private readonly CurrentLandlord $current,
    ) {}

    public function create(User $user): bool
    {
        $id = $this->current->id();

        return $id !== null && $this->access->allows($user, $id, LandlordPermission::LeasesManage);
    }

    public function update(User $user, Lease $lease): bool
    {
        return $this->access->allows($user, $lease->landlord_id, LandlordPermission::LeasesManage);
    }
}
