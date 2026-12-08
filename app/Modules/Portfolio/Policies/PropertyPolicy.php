<?php

namespace App\Modules\Portfolio\Policies;

use App\Models\User;
use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Models\Property;

class PropertyPolicy
{
    public function __construct(
        private readonly LandlordAccess $access,
        private readonly CurrentLandlord $current,
    ) {}

    public function viewAny(User $user): bool
    {
        return $this->create($user);
    }

    public function create(User $user): bool
    {
        $landlordId = $this->current->id();

        return $landlordId !== null && $this->access->isOwner($user, $landlordId);
    }

    public function view(User $user, Property $property): bool
    {
        return $this->access->isOwner($user, $property->landlord_id);
    }

    public function update(User $user, Property $property): bool
    {
        return $this->access->isOwner($user, $property->landlord_id);
    }

    public function delete(User $user, Property $property): bool
    {
        return $this->access->isOwner($user, $property->landlord_id);
    }
}
