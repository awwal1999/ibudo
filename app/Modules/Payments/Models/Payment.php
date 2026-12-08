<?php

namespace App\Modules\Payments\Models;

use App\Models\User;
use App\Modules\Payments\Enums\PaymentMethod;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Portfolio\Access\AccessScope;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Casts\MoneyCast;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $landlord_id
 * @property int $lease_id
 * @property int $tenant_id
 * @property PaymentMethod $method
 * @property Money $amount
 * @property PaymentStatus $status
 * @property CarbonImmutable $paid_on
 * @property string|null $note
 * @property string|null $proof_path
 * @property int|null $recorded_by_user_id
 * @property Carbon|null $reversed_at
 * @property int|null $reversed_by_user_id
 * @property string|null $reversal_reason
 * @property string|null $idempotency_key
 * @property Carbon|null $created_at
 * @property-read Lease $lease
 * @property-read Tenant $tenant
 * @property-read User|null $recordedBy
 * @property-read Collection<int, PaymentAllocation> $allocations
 */
class Payment extends Model
{
    protected function casts(): array
    {
        return [
            'method' => PaymentMethod::class,
            'status' => PaymentStatus::class,
            'amount' => MoneyCast::class.':amount,currency',
            'paid_on' => 'immutable_date',
            'reversed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Lease, $this>
     */
    public function lease(): BelongsTo
    {
        return $this->belongsTo(Lease::class);
    }

    /**
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }

    /**
     * @return HasMany<PaymentAllocation, $this>
     */
    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class);
    }

    /**
     * Payments on leases the scope can see.
     *
     * @param  Builder<Payment>  $query
     */
    public function scopeVisibleTo(Builder $query, AccessScope $scope): void
    {
        $query->where('payments.landlord_id', $scope->landlordId);

        if (! $scope->coversAllProperties()) {
            $query->whereIn('payments.lease_id', Lease::query()->visibleTo($scope)->select('leases.id'));
        }
    }
}
