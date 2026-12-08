<?php

namespace App\Modules\Portfolio\Policies;

use App\Models\User;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Models\Property;

class PropertyPolicy
{
    public function __construct(private readonly LandlordAccess $access) {}

    /**
     * Owners and every active manager of the current landlord may list (their visible) properties.
     */
    public function viewAny(User $user): bool
    {
        return $this->access->forUser($user) !== null;
    }

    public function create(User $user): bool
    {
        return $this->access->forUser($user)?->canCreateProperties() ?? false;
    }

    public function view(User $user, Property $property): bool
    {
        return $this->access->forUser($user)?->includes($property->landlord_id, $property->id) ?? false;
    }

    public function update(User $user, Property $property): bool
    {
        return $this->access->forUser($user)?->canManageProperty($property->landlord_id, $property->id) ?? false;
    }

    public function delete(User $user, Property $property): bool
    {
        return $this->access->isOwner($user, $property->landlord_id);
    }
}
