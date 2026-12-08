<?php

namespace App\Modules\Portfolio\Models;

use App\Models\User;
use App\Modules\Portfolio\Access\AccessScope;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\ManagerScope;
use Carbon\CarbonImmutable;
use Database\Factories\ManagerAssignmentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * @property int $id
 * @property int $manager_user_id
 * @property int $landlord_id
 * @property ManagerScope $scope
 * @property list<string> $permissions
 * @property CarbonImmutable|null $revoked_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read User $manager
 * @property-read Landlord $landlord
 * @property-read Collection<int, Property> $properties
 */
class ManagerAssignment extends Model
{
    /** @use HasFactory<ManagerAssignmentFactory> */
    use HasFactory;

    protected $fillable = ['scope', 'permissions'];

    protected function casts(): array
    {
        return [
            'scope' => ManagerScope::class,
            'permissions' => 'array',
            'revoked_at' => 'datetime',
        ];
    }

    protected static function newFactory(): ManagerAssignmentFactory
    {
        return ManagerAssignmentFactory::new();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_user_id');
    }

    /**
     * @return BelongsTo<Landlord, $this>
     */
    public function landlord(): BelongsTo
    {
        return $this->belongsTo(Landlord::class);
    }

    /**
     * @return BelongsToMany<Property, $this>
     */
    public function properties(): BelongsToMany
    {
        return $this->belongsToMany(Property::class, 'manager_assignment_property');
    }

    /**
     * @param  Builder<ManagerAssignment>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('manager_assignments.revoked_at');
    }

    /**
     * Stored permissions that an owner can currently grant; anything else stored is ignored.
     *
     * @return list<LandlordPermission>
     */
    public function permissionList(): array
    {
        return LandlordPermission::filterAssignable($this->permissions);
    }

    public function toAccessScope(): AccessScope
    {
        return new AccessScope(
            landlordId: $this->landlord_id,
            userId: $this->manager_user_id,
            owner: false,
            allProperties: $this->scope === ManagerScope::All,
            propertyIds: array_values($this->properties->map(fn (Property $property) => $property->id)->sort()->all()),
            permissions: $this->permissionList(),
        );
    }
}
