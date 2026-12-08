<?php

namespace App\Modules\Portfolio\Policies;

use App\Models\User;
use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Models\ManagerAssignment;

/**
 * Managing managers is owner-only, always.
 */
class ManagerAssignmentPolicy
{
    public function __construct(
        private readonly LandlordAccess $access,
        private readonly CurrentLandlord $current,
    ) {}

    public function viewAny(User $user): bool
    {
        $landlordId = $this->current->id();

        return $landlordId !== null && $this->access->isOwner($user, $landlordId);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, ManagerAssignment $assignment): bool
    {
        return $assignment->revoked_at === null && $this->access->isOwner($user, $assignment->landlord_id);
    }

    public function delete(User $user, ManagerAssignment $assignment): bool
    {
        return $this->update($user, $assignment);
    }
}
