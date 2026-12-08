<?php

namespace App\Modules\Portfolio\Access;

use App\Models\User;
use App\Modules\Portfolio\Enums\LandlordPermission;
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
            $this->scopes[$key] = $this->load($user, $landlordId);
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

    private function load(User $user, int $landlordId): ?AccessScope
    {
        if ($this->isOwner($user, $landlordId)) {
            return AccessScope::forOwner($landlordId, $user->id);
        }

        $assignment = ManagerAssignment::query()
            ->active()
            ->where('manager_user_id', $user->id)
            ->where('landlord_id', $landlordId)
            ->with('properties:id')
            ->first();

        return $assignment?->toAccessScope();
    }
}
