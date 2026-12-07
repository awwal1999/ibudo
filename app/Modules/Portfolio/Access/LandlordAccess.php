<?php

namespace App\Modules\Portfolio\Access;

use App\Models\User;
use App\Modules\Portfolio\Enums\LandlordPermission;

final class LandlordAccess
{
    public function __construct(private readonly CurrentLandlord $current) {}

    /**
     * The user owns the landlord account that is the current context and $landlordId is that account.
     */
    public function isOwner(User $user, int $landlordId): bool
    {
        return $this->current->isResolved()
            && $this->current->id() === $landlordId
            && $this->current->get()->owner_user_id === $user->id;
    }

    /**
     * Phase 2a: owners hold every permission. Phase 2b adds manager assignments here.
     */
    public function allows(User $user, int $landlordId, LandlordPermission $permission): bool
    {
        return $this->isOwner($user, $landlordId);
    }
}
