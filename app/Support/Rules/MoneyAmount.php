<?php

namespace App\Support\Rules;

use App\Support\Money;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use InvalidArgumentException;

/**
 * A positive naira amount typed by a user, e.g. "1,200,000" or "1200000.50", at most ₦999,999,999,999.99.
 */
final class MoneyAmount implements ValidationRule
{
    public function __construct(private readonly string $label = 'Amount') {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $raw = is_string($value) || is_int($value) ? trim((string) $value) : '';

        try {
            $money = Money::fromDecimal($raw, 'NGN');
        } catch (InvalidArgumentException) {
            $integerDigits = strlen(str_replace(',', '', explode('.', $raw)[0]));
            $wellFormed = preg_match('/^[\d,]+(?:\.\d{1,2})?\z/', $raw) === 1;

            $fail($wellFormed && $integerDigits > Money::MAX_INPUT_INTEGER_DIGITS
                ? "{$this->label} cannot be more than ₦999,999,999,999.99."
                : 'Enter an amount in naira, e.g. 1,200,000 or 1200000.50.');

            return;
        }

        if ($money->amount <= 0) {
            $fail("{$this->label} must be more than zero.");
        }
    }
}
