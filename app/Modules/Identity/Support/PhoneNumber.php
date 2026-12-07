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
}
