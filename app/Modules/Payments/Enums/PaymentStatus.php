<?php

namespace App\Modules\Payments\Enums;

enum PaymentStatus: string
{
    case Succeeded = 'succeeded';
    case Reversed = 'reversed';

    public function label(): string
    {
        return match ($this) {
            self::Succeeded => 'Received',
            self::Reversed => 'Reversed',
        };
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $status) => ['value' => $status->value, 'label' => $status->label()], self::cases());
    }
}
