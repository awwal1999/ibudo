<?php

namespace App\Modules\Tenancy\Models;

use App\Models\User;
use App\Modules\Portfolio\Access\AccessScope;
use App\Modules\Portfolio\Models\Landlord;
use Database\Factories\TenantFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $landlord_id
 * @property int|null $user_id
 * @property int|null $created_by_user_id
 * @property string $name
 * @property string $phone
 * @property string|null $email
 * @property-read Landlord $landlord
 */
class Tenant extends Model
{
    /** @use HasFactory<TenantFactory> */
    use HasFactory;

    protected $fillable = ['name', 'phone', 'email'];

    protected static function newFactory(): TenantFactory
    {
        return TenantFactory::new();
    }

    /**
     * @return BelongsTo<Landlord, $this>
     */
    public function landlord(): BelongsTo
    {
        return $this->belongsTo(Landlord::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isOffline(): bool
    {
        return $this->user_id === null;
    }

    /**
     * @return HasMany<Lease, $this>
     */
    public function leases(): HasMany
    {
        return $this->hasMany(Lease::class);
    }

    /**
     * Scope=all: every tenant of the landlord. Scope=selected: tenants with any lease (past, current,
     * upcoming) in a selected property, plus tenants the user created that have no leases yet.
     *
     * @param  Builder<Tenant>  $query
     */
    public function scopeVisibleTo(Builder $query, AccessScope $scope): void
    {
        $query->where('tenants.landlord_id', $scope->landlordId);

        if ($scope->coversAllProperties()) {
            return;
        }

        $query->where(function ($visible) use ($scope): void {
            $visible
                ->whereExists(function ($leases) use ($scope): void {
                    $leases->selectRaw('1')
                        ->from('leases')
                        ->join('units', 'units.id', '=', 'leases.unit_id')
                        ->whereColumn('leases.tenant_id', 'tenants.id')
                        ->whereIn('units.property_id', $scope->propertyIds);
                })
                ->orWhere(function ($own) use ($scope): void {
                    $own->where('tenants.created_by_user_id', $scope->userId)
                        ->whereNotExists(function ($leases): void {
                            $leases->selectRaw('1')
                                ->from('leases')
                                ->whereColumn('leases.tenant_id', 'tenants.id');
                        });
                });
        });
    }

    public function isVisibleTo(AccessScope $scope): bool
    {
        if ($this->landlord_id !== $scope->landlordId) {
            return false;
        }

        return $scope->coversAllProperties()
            || self::query()->visibleTo($scope)->whereKey($this->id)->exists();
    }
}
