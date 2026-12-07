<?php

namespace App\Modules\Identity\Support;

use Propaganistas\LaravelPhone\PhoneNumber as LibPhoneNumber;
use Throwable;

final class PhoneNumber
{
    public static function normalize(string $raw, string $country = 'NG'): ?string
    {
        if (trim($raw) === '') {
            return null;
        }

        try {
            $phone = new LibPhoneNumber($raw, $country);

            return $phone->isValid() ? $phone->formatE164() : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Mask an E.164 number for display: keep the country code and network prefix plus the last 3 digits.
     */
    public static function mask(string $e164): string
    {
        $visibleStart = 7;
        $visibleEnd = 3;
        $hidden = max(0, strlen($e164) - $visibleStart - $visibleEnd);

        return substr($e164, 0, $visibleStart).str_repeat('*', $hidden).substr($e164, -$visibleEnd);
    }
}
