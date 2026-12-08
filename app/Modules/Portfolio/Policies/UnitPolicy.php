<?php

namespace App\Modules\Portfolio\Policies;

use App\Models\User;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Models\Unit;

class UnitPolicy
{
    public function __construct(private readonly LandlordAccess $access) {}

    public function update(User $user, Unit $unit): bool
    {
        return $this->access->forUser($user)?->canManageProperty($unit->landlord_id, $unit->property_id) ?? false;
    }

    public function delete(User $user, Unit $unit): bool
    {
        return $this->access->isOwner($user, $unit->landlord_id);
    }
}
