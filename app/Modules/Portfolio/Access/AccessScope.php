<?php

namespace App\Modules\Portfolio\Access;

use App\Modules\Portfolio\Enums\LandlordPermission;

/**
 * What one user may see and do for one landlord during the current request.
 */
final readonly class AccessScope
{
    /**
     * @param  list<int>  $propertyIds  Selected properties; ignored when the scope covers all properties.
     * @param  list<LandlordPermission>  $permissions
     */
    public function __construct(
        public int $landlordId,
        public int $userId,
        public bool $owner,
        public bool $allProperties,
        public array $propertyIds,
        public array $permissions,
    ) {}

    public static function forOwner(int $landlordId, int $userId): self
    {
        return new self($landlordId, $userId, true, true, [], LandlordPermission::cases());
    }

    public function coversAllProperties(): bool
    {
        return $this->owner || $this->allProperties;
    }

    public function covers(int $propertyId): bool
    {
        return $this->coversAllProperties() || in_array($propertyId, $this->propertyIds, true);
    }

    public function includes(int $landlordId, int $propertyId): bool
    {
        return $landlordId === $this->landlordId && $this->covers($propertyId);
    }

    public function grants(LandlordPermission $permission): bool
    {
        return $this->owner || in_array($permission, $this->permissions, true);
    }

    public function canCreateProperties(): bool
    {
        return $this->owner || ($this->allProperties && $this->grants(LandlordPermission::PropertiesManage));
    }

    public function canManageProperty(int $landlordId, int $propertyId): bool
    {
        return $this->includes($landlordId, $propertyId) && $this->grants(LandlordPermission::PropertiesManage);
    }

    /**
     * @return list<string>
     */
    public function permissionValues(): array
    {
        return array_map(fn (LandlordPermission $permission) => $permission->value, $this->permissions);
    }
}
