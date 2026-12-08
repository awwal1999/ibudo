<?php

namespace App\Modules\Billing\Models;

use App\Modules\Billing\Enums\InvoiceLineType;
use App\Support\Casts\MoneyCast;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $invoice_id
 * @property InvoiceLineType $type
 * @property string $name
 * @property Money $amount
 * @property Money $paid_amount
 * @property int|null $charge_template_id
 * @property int|null $late_fee_seq
 * @property Carbon|null $waived_at
 * @property int|null $waived_by_user_id
 * @property-read Invoice $invoice
 */
class InvoiceLine extends Model
{
    protected function casts(): array
    {
        return [
            'type' => InvoiceLineType::class,
            'amount' => MoneyCast::class.':amount,currency',
            'paid_amount' => MoneyCast::class.':paid_amount,currency',
            'charge_template_id' => 'integer',
            'late_fee_seq' => 'integer',
            'waived_at' => 'datetime',
            'waived_by_user_id' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Invoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function isWaived(): bool
    {
        return $this->waived_at !== null;
    }
}
