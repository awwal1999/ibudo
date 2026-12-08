<?php

namespace App\Modules\Payments\Enums;

enum PaymentEventKind: string
{
    case OnTime = 'on_time';
    case Late = 'late';
    case Partial = 'partial';
    case Overdue = 'overdue';

    public function label(): string
    {
        return match ($this) {
            self::OnTime => 'Paid on time',
            self::Late => 'Paid late',
            self::Partial => 'Part payment',
            self::Overdue => 'Overdue',
        };
    }
}
