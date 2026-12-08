<?php

namespace App\Modules\Portfolio\Models;

use App\Modules\Portfolio\Access\AccessScope;
use Database\Factories\UnitFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $landlord_id
 * @property int $property_id
 * @property string $label
 * @property-read Property $property
 */
class Unit extends Model
{
    /** @use HasFactory<UnitFactory> */
    use HasFactory;

    protected $fillable = ['label'];

    protected static function newFactory(): UnitFactory
    {
        return UnitFactory::new();
    }

    /**
     * @return BelongsTo<Property, $this>
     */
    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    /**
     * Units in properties the scope covers.
     *
     * @param  Builder<Unit>  $query
     */
    public function scopeVisibleTo(Builder $query, AccessScope $scope): void
    {
        $query->where('units.landlord_id', $scope->landlordId);

        if (! $scope->coversAllProperties()) {
            $query->whereIn('units.property_id', $scope->propertyIds);
        }
    }
}
