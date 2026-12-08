<?php

namespace App\Modules\Billing\Models;

use App\Modules\Billing\Enums\InvoiceLineType;
use App\Support\Casts\MoneyCast;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $invoice_id
 * @property InvoiceLineType $type
 * @property string $name
 * @property Money $amount
 * @property Money $paid_amount
 * @property int|null $charge_template_id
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
        ];
    }

    /**
     * @return BelongsTo<Invoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
