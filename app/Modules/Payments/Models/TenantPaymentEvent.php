<?php

namespace App\Modules\Payments\Models;

use App\Modules\Billing\Models\Invoice;
use App\Modules\Payments\Enums\PaymentEventKind;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Casts\MoneyCast;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One payment outcome in a tenant's history. Append-only: only reversed_at may be set, once (Postgres trigger
 * tenant_payment_events_guard plus these model guards). Written only by PaymentHistory.
 *
 * @property int $id
 * @property int $landlord_id
 * @property int $tenant_id
 * @property int $lease_id
 * @property int $invoice_id
 * @property int|null $payment_id
 * @property PaymentEventKind $kind
 * @property int $days_late
 * @property Money $amount
 * @property CarbonImmutable $occurred_on
 * @property Carbon|null $reversed_at
 * @property-read Lease $lease
 * @property-read Invoice $invoice
 */
class TenantPaymentEvent extends Model
{
    protected function casts(): array
    {
        return [
            'kind' => PaymentEventKind::class,
            'days_late' => 'integer',
            'amount' => MoneyCast::class.':amount,currency',
            'occurred_on' => 'immutable_date',
            'reversed_at' => 'datetime',
            'payment_id' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $event): void {
            $changed = array_diff(array_keys($event->getDirty()), ['reversed_at', 'updated_at']);

            if ($changed !== [] || $event->getOriginal('reversed_at') !== null) {
                throw new LogicException('Payment events are append-only.');
            }
        });
        static::deleting(fn () => throw new LogicException('Payment events are append-only.'));
    }

    /**
     * @return BelongsTo<Lease, $this>
     */
    public function lease(): BelongsTo
    {
        return $this->belongsTo(Lease::class);
    }

    /**
     * @return BelongsTo<Invoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
