<?php

namespace App\Modules\Payments\Models;

use App\Modules\Billing\Models\InvoiceLine;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $payment_id
 * @property int $invoice_line_id
 * @property int $amount
 * @property-read InvoiceLine $invoiceLine
 */
class PaymentAllocation extends Model
{
    protected function casts(): array
    {
        return ['amount' => 'integer'];
    }

    /**
     * @return BelongsTo<InvoiceLine, $this>
     */
    public function invoiceLine(): BelongsTo
    {
        return $this->belongsTo(InvoiceLine::class);
    }
}
