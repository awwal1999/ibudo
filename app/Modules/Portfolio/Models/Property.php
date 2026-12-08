<?php

namespace App\Modules\Portfolio\Models;

use App\Modules\Portfolio\Access\AccessScope;
use App\Modules\Portfolio\Enums\PropertyType;
use Database\Factories\PropertyFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $landlord_id
 * @property string $name
 * @property string $address
 * @property PropertyType $type
 * @property int|null $units_count
 */
class Property extends Model
{
    /** @use HasFactory<PropertyFactory> */
    use HasFactory;

    protected $fillable = ['name', 'address', 'type'];

    protected function casts(): array
    {
        return ['type' => PropertyType::class];
    }

    protected static function newFactory(): PropertyFactory
    {
        return PropertyFactory::new();
    }

    /**
     * @return BelongsTo<Landlord, $this>
     */
    public function landlord(): BelongsTo
    {
        return $this->belongsTo(Landlord::class);
    }

    /**
     * @return HasMany<Unit, $this>
     */
    public function units(): HasMany
    {
        return $this->hasMany(Unit::class);
    }

    /**
     * Properties of the scope's landlord that the scope covers.
     *
     * @param  Builder<Property>  $query
     */
    public function scopeVisibleTo(Builder $query, AccessScope $scope): void
    {
        $query->where('properties.landlord_id', $scope->landlordId);

        if (! $scope->coversAllProperties()) {
            $query->whereIn('properties.id', $scope->propertyIds);
        }
    }
}
