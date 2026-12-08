<?php

namespace App\Modules\Tenancy\Enums;

enum LateFeeType: string
{
    case None = 'none';
    case Flat = 'flat';
    case Percent = 'percent';

    public function label(): string
    {
        return match ($this) {
            self::None => 'No late fee',
            self::Flat => 'Fixed amount',
            self::Percent => 'Percentage of unpaid rent and dues',
        };
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $type) => ['value' => $type->value, 'label' => $type->label()], self::cases());
    }
}
