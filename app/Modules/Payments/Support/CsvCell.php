<?php

namespace App\Modules\Payments\Support;

/**
 * Stops spreadsheet apps from executing user text as a formula (CSV injection).
 */
final class CsvCell
{
    public static function text(string $value): string
    {
        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }
}
