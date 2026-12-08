<?php

namespace App\Modules\Tenancy\Models;

use App\Modules\Portfolio\Access\AccessScope;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Data\LateFeeSettings;
use App\Modules\Tenancy\Enums\LateFeeType;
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
 * @property CarbonImmutable|null $terminated_on
 * @property CarbonImmutable $billing_starts_on
 * @property LateFeeType $late_fee_type
 * @property int|null $late_fee_value
 * @property int $late_fee_grace_days
 * @property bool $late_fee_recurring
 * @property-read Unit $unit
 * @property-read Tenant $tenant
 */
class Lease extends Model
{
    /** @use HasFactory<LeaseFactory> */
    use HasFactory;

    protected $fillable = ['starts_on', 'ends_on', 'period', 'rent'];

    /**
     * Column defaults, so a lease built in memory reads "no late fee" before it is saved and refreshed.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'late_fee_type' => 'none',
        'late_fee_grace_days' => 0,
        'late_fee_recurring' => false,
    ];

    protected function casts(): array
    {
        return [
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'period' => LeasePeriod::class,
            'status' => LeaseStatus::class,
            'ended_at' => 'datetime',
            'terminated_on' => 'immutable_date',
            'billing_starts_on' => 'immutable_date',
            'late_fee_type' => LateFeeType::class,
            'late_fee_value' => 'integer',
            'late_fee_grace_days' => 'integer',
            'late_fee_recurring' => 'boolean',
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
     * The tenant's last day in the unit: the termination date when ended early, else the contract end.
     */
    public function lastDay(): CarbonImmutable
    {
        return $this->terminated_on ?? $this->ends_on;
    }

    public function lateFee(): LateFeeSettings
    {
        return LateFeeSettings::fromLease($this);
    }

    /**
     * Clamp a date into this lease's term (compared as Y-m-d strings; dates are UTC-midnight casts).
     */
    public function clampToTerm(CarbonImmutable $date): CarbonImmutable
    {
        $day = $date->toDateString();

        if ($day < $this->starts_on->toDateString()) {
            return $this->starts_on;
        }

        if ($day > $this->ends_on->toDateString()) {
            return $this->ends_on;
        }

        return CarbonImmutable::parse($day);
    }

    /**
     * A cancelled lease is zero-length: its last day is before its start. It never blocks the unit or bills.
     */
    public function isCancelled(): bool
    {
        return $this->terminated_on !== null
            && $this->terminated_on->toDateString() < $this->starts_on->toDateString();
    }

    /**
     * The status shown to people: a cancelled lease reads "Cancelled" rather than "Ended".
     */
    public function statusLabel(): string
    {
        return $this->isCancelled() ? 'Cancelled' : $this->status->label();
    }

    /**
     * Last day of the first rent period (capped at ends_on). Cancelling is allowed up to this day (Task 13).
     */
    public function firstPeriodEnd(): CarbonImmutable
    {
        $end = $this->starts_on->addMonthsNoOverflow($this->period->months())->subDay();

        return $end->toDateString() > $this->ends_on->toDateString() ? $this->ends_on : $end;
    }

    /**
     * Leases that were not cancelled (see isCancelled()).
     *
     * @param  Builder<Lease>  $query
     */
    public function scopeNotCancelled(Builder $query): void
    {
        $query->where(fn (Builder $q) => $q
            ->whereNull('leases.terminated_on')
            ->orWhereColumn('leases.terminated_on', '>=', 'leases.starts_on'));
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
