<?php

namespace App\Support;

use InvalidArgumentException;
use JsonSerializable;

final readonly class Money implements JsonSerializable
{
    /** Most integer naira digits a user may type (₦999,999,999,999.99). */
    public const MAX_INPUT_INTEGER_DIGITS = 12;

    /** Largest typed amount in minor units. */
    public const MAX_INPUT_AMOUNT = 99_999_999_999_999;

    private function __construct(
        public int $amount,
        public string $currency,
    ) {}

    public static function of(int $amount, string $currency): self
    {
        if (preg_match('/^[A-Z]{3}\z/', $currency) !== 1) {
            throw new InvalidArgumentException("Invalid currency [{$currency}].");
        }

        return new self($amount, $currency);
    }

    public static function zero(string $currency): self
    {
        return self::of(0, $currency);
    }

    public function add(Money $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->amount + $other->amount, $this->currency);
    }

    public function subtract(Money $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->amount - $other->amount, $this->currency);
    }

    /**
     * Percentage expressed in basis points (150 = 1.5%), rounded half away from zero.
     */
    public function percentageBps(int $bps): self
    {
        $product = $this->amount * $bps;
        $absolute = intdiv(abs($product) + 5000, 10000);

        return new self($product < 0 ? -$absolute : $absolute, $this->currency);
    }

    public function isZero(): bool
    {
        return $this->amount === 0;
    }

    public function isNegative(): bool
    {
        return $this->amount < 0;
    }

    public function equals(Money $other): bool
    {
        return $this->currency === $other->currency && $this->amount === $other->amount;
    }

    public function greaterThan(Money $other): bool
    {
        $this->assertSameCurrency($other);

        return $this->amount > $other->amount;
    }

    /**
     * Parse a user-typed decimal amount for a two-decimal currency (e.g. "1,200,000.50"), capped at
     * MAX_INPUT_AMOUNT so sums stay far below JS 2^53 and int64 overflow.
     */
    public static function fromDecimal(string $value, string $currency): self
    {
        $trimmed = trim($value);

        if (preg_match('/^(\d{1,3}(?:,\d{3})+|\d{1,15})(?:\.(\d{1,2}))?\z/', $trimmed, $matches) !== 1) {
            throw new InvalidArgumentException("Invalid amount [{$value}].");
        }

        $integer = str_replace(',', '', $matches[1]);

        if (strlen($integer) > self::MAX_INPUT_INTEGER_DIGITS) {
            throw new InvalidArgumentException("Amount [{$value}] exceeds the maximum.");
        }

        $minor = ((int) $integer) * 100 + (int) str_pad($matches[2] ?? '', 2, '0');

        return self::of($minor, $currency);
    }

    public function toDecimalString(): string
    {
        // Work on the non-positive side so PHP_INT_MIN never overflows abs().
        $nonPositive = $this->amount < 0 ? $this->amount : -$this->amount;
        $major = ltrim((string) intdiv($nonPositive, 100), '-');
        $minor = str_pad((string) -($nonPositive % 100), 2, '0', STR_PAD_LEFT);

        return ($this->amount < 0 ? '-' : '').$major.'.'.$minor;
    }

    /**
     * @return array{amount: int, currency: string}
     */
    public function jsonSerialize(): array
    {
        return ['amount' => $this->amount, 'currency' => $this->currency];
    }

    private function assertSameCurrency(Money $other): void
    {
        if ($this->currency !== $other->currency) {
            throw new InvalidArgumentException("Currency mismatch [{$this->currency}] vs [{$other->currency}].");
        }
    }
}
