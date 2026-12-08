<?php

namespace App\Modules\Tenancy\Rules;

use App\Modules\Tenancy\Data\LateFeeSettings;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use InvalidArgumentException;

/**
 * A late-fee percentage typed by a user: more than 0, at most 100, up to 2 decimals (5 or 5.25).
 */
final class LateFeePercent implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        try {
            $bps = LateFeeSettings::percentToBps(is_string($value) || is_int($value) ? (string) $value : '');
        } catch (InvalidArgumentException) {
            $fail('Enter a percentage with up to 2 decimals, e.g. 5 or 5.25.');

            return;
        }

        if ($bps <= 0 || $bps > LateFeeSettings::MAX_PERCENT_BPS) {
            $fail('The percentage must be more than 0 and at most 100.');
        }
    }
}
