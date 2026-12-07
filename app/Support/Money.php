<?php

namespace App\Support;

use InvalidArgumentException;

final readonly class Money
{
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

    private function assertSameCurrency(Money $other): void
    {
        if ($this->currency !== $other->currency) {
            throw new InvalidArgumentException("Currency mismatch [{$this->currency}] vs [{$other->currency}].");
        }
    }
}
