<?php

namespace App\Modules\Payments\Enums;

enum PaymentMethod: string
{
    case Offline = 'offline';

    public function label(): string
    {
        return match ($this) {
            self::Offline => 'Recorded offline',
        };
    }
}
