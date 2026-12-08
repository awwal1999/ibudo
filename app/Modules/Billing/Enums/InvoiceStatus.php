<?php

namespace App\Modules\Billing\Enums;

enum InvoiceStatus: string
{
    case Open = 'open';
    case PartiallyPaid = 'partially_paid';
    case Paid = 'paid';
    case Void = 'void';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Unpaid',
            self::PartiallyPaid => 'Part paid',
            self::Paid => 'Paid',
            self::Void => 'Void',
        };
    }
}
