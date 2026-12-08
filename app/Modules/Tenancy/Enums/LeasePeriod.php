<?php

namespace App\Modules\Tenancy\Enums;

enum LeasePeriod: string
{
    case Annual = 'annual';
    case Biannual = 'biannual';
    case Quarterly = 'quarterly';
    case Monthly = 'monthly';

    public function label(): string
    {
        return match ($this) {
            self::Annual => 'Yearly',
            self::Biannual => 'Every 6 months',
            self::Quarterly => 'Every 3 months',
            self::Monthly => 'Monthly',
        };
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $period) => ['value' => $period->value, 'label' => $period->label()], self::cases());
    }
}
