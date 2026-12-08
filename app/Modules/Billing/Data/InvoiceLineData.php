<?php

namespace App\Modules\Billing\Data;

use App\Modules\Billing\Enums\InvoiceLineType;
use App\Support\Money;

final readonly class InvoiceLineData
{
    public function __construct(
        public InvoiceLineType $type,
        public string $name,
        public Money $amount,
        public ?int $chargeTemplateId = null,
    ) {}
}
