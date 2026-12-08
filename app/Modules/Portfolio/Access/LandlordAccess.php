<?php

namespace App\Modules\Portfolio\Access;

use App\Models\User;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Models\Landlord;
use App\Modules\Portfolio\Models\ManagerAssignment;
use Illuminate\Auth\Access\AuthorizationException;

final class LandlordAccess
{
    /** @var array<string, AccessScope|null> */
    private array $scopes = [];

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
     * The user's access to the current landlord, loaded once per request (owner or active manager assignment).
     */
    public function forUser(User $user): ?AccessScope
    {
        $landlordId = $this->current->id();

        if ($landlordId === null) {
            return null;
        }

        $key = $user->id.':'.$landlordId;

        if (! array_key_exists($key, $this->scopes)) {
            $this->scopes[$key] = $this->load($user);
        }

        return $this->scopes[$key];
    }

    /**
     * @throws AuthorizationException
     */
    public function forUserOrFail(User $user): AccessScope
    {
        return $this->forUser($user) ?? throw new AuthorizationException;
    }

    public function allows(User $user, int $landlordId, LandlordPermission $permission, ?int $propertyId = null): bool
    {
        $scope = $this->forUser($user);

        return $scope !== null
            && $scope->landlordId === $landlordId
            && $scope->grants($permission)
            && ($propertyId === null || $scope->covers($propertyId));
    }

    public function flush(): void
    {
        $this->scopes = [];
    }

    /**
     * The user's access to any given landlord (owner or active manager assignment), uncached and independent
     * of the current context.
     */
    public function scopeFor(User $user, Landlord $landlord): ?AccessScope
    {
        if ($landlord->owner_user_id === $user->id) {
            return AccessScope::forOwner($landlord->id, $user->id);
        }

        $assignment = ManagerAssignment::query()
            ->active()
            ->where('manager_user_id', $user->id)
            ->where('landlord_id', $landlord->id)
            ->with('properties:id')
            ->first();

        return $assignment?->toAccessScope();
    }

    private function load(User $user): ?AccessScope
    {
        return $this->scopeFor($user, $this->current->get());
    }
}
