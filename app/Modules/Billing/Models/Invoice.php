<?php

namespace App\Modules\Billing\Models;

use App\Modules\Billing\Enums\InvoiceKind;
use App\Modules\Billing\Enums\InvoiceLineType;
use App\Modules\Billing\Enums\InvoiceStatus;
use App\Modules\Portfolio\Access\AccessScope;
use App\Modules\Tenancy\Models\Lease;
use App\Support\BusinessDate;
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
 * @property InvoiceKind $kind
 * @property CarbonImmutable|null $period_start
 * @property CarbonImmutable|null $period_end
 * @property CarbonImmutable $due_on
 * @property InvoiceStatus $status
 * @property Money $total
 * @property Money $paid_amount
 * @property Carbon $issued_at
 * @property Carbon|null $voided_at
 * @property int|null $voided_by_user_id
 * @property string|null $idempotency_key
 * @property-read Lease $lease
 * @property-read Collection<int, InvoiceLine> $lines
 */
class Invoice extends Model
{
    protected function casts(): array
    {
        return [
            'kind' => InvoiceKind::class,
            'status' => InvoiceStatus::class,
            'period_start' => 'immutable_date',
            'period_end' => 'immutable_date',
            'due_on' => 'immutable_date',
            'total' => MoneyCast::class.':total,currency',
            'paid_amount' => MoneyCast::class.':paid_amount,currency',
            'issued_at' => 'datetime',
            'voided_at' => 'datetime',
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
     * Lines in allocation order: rent, dues, late fee, one-off, then id.
     *
     * @return HasMany<InvoiceLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class)
            ->orderByRaw(InvoiceLineType::orderSql('invoice_lines.type'))
            ->orderBy('invoice_lines.id');
    }

    public function outstanding(): Money
    {
        return $this->total->subtract($this->paid_amount);
    }

    /**
     * Recompute paid_amount from the lines, then the status. Void invoices are left alone.
     */
    public function syncPaid(?CarbonImmutable $today = null): void
    {
        if ($this->status === InvoiceStatus::Void) {
            return;
        }

        $paid = (int) InvoiceLine::query()->where('invoice_id', $this->id)->sum('paid_amount');

        $this->paid_amount = Money::of($paid, $this->total->currency);
        $this->refreshStatus($today);
    }

    /**
     * Recompute the status from paid_amount, total and due_on (InvoiceStatus::for) and save. Void stays void.
     */
    public function refreshStatus(?CarbonImmutable $today = null): void
    {
        if ($this->status === InvoiceStatus::Void) {
            return;
        }

        $this->status = InvoiceStatus::for($this->paid_amount->amount, $this->total->amount, $this->due_on, $today ?? BusinessDate::today());
        $this->save();
    }

    /**
     * Invoices on leases the scope can see.
     *
     * @param  Builder<Invoice>  $query
     */
    public function scopeVisibleTo(Builder $query, AccessScope $scope): void
    {
        $query->where('invoices.landlord_id', $scope->landlordId);

        if (! $scope->coversAllProperties()) {
            $query->whereIn('invoices.lease_id', Lease::query()->visibleTo($scope)->select('leases.id'));
        }
    }
}
