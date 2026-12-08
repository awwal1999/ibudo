<?php

namespace App\Modules\Billing\Enums;

enum InvoiceLineType: string
{
    case Rent = 'rent';
    case Dues = 'dues';
    case LateFee = 'late_fee';
    case OneOff = 'one_off';

    public function label(): string
    {
        return match ($this) {
            self::Rent => 'Rent',
            self::Dues => 'Dues',
            self::LateFee => 'Late fee',
            self::OneOff => 'Charge',
        };
    }

    /**
     * SQL ordering lines in allocation order (rent, dues, late fee, one-off). $column is a trusted identifier.
     *
     * @param  literal-string  $column
     * @return literal-string
     */
    public static function orderSql(string $column): string
    {
        return "case {$column} when 'rent' then 0 when 'dues' then 1 when 'late_fee' then 2 else 3 end";
    }
}
