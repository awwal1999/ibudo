<?php

namespace App\Modules\Tenancy\Models;

use App\Modules\Portfolio\Access\AccessScope;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Support\Casts\MoneyCast;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Database\Factories\LeaseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $landlord_id
 * @property int $unit_id
 * @property int $tenant_id
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable $ends_on
 * @property Money $rent
 * @property LeasePeriod $period
 * @property LeaseStatus $status
 * @property Carbon|null $ended_at
 * @property-read Unit $unit
 * @property-read Tenant $tenant
 */
class Lease extends Model
{
    /** @use HasFactory<LeaseFactory> */
    use HasFactory;

    protected $fillable = ['starts_on', 'ends_on', 'period', 'rent'];

    protected function casts(): array
    {
        return [
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'period' => LeasePeriod::class,
            'status' => LeaseStatus::class,
            'ended_at' => 'datetime',
            'rent' => MoneyCast::class.':rent_amount,currency',
        ];
    }

    protected static function newFactory(): LeaseFactory
    {
        return LeaseFactory::new();
    }

    /**
     * @return BelongsTo<Unit, $this>
     */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    /**
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * Leases on units in properties the scope covers.
     *
     * @param  Builder<Lease>  $query
     */
    public function scopeVisibleTo(Builder $query, AccessScope $scope): void
    {
        $query->where('leases.landlord_id', $scope->landlordId);

        if (! $scope->coversAllProperties()) {
            $query->whereIn(
                'leases.unit_id',
                Unit::query()->select('units.id')->whereIn('units.property_id', $scope->propertyIds),
            );
        }
    }
}
