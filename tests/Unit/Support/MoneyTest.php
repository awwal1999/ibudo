<?php

namespace Tests\Unit\Support;

use App\Support\Money;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class MoneyTest extends TestCase
{
    public function test_it_holds_minor_units_and_currency(): void
    {
        $money = Money::of(150000, 'NGN');

        $this->assertSame(150000, $money->amount);
        $this->assertSame('NGN', $money->currency);
    }

    public function test_it_rejects_invalid_currency(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Money::of(100, 'naira');
    }

    public function test_it_rejects_currency_with_trailing_newline(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Money::of(100, "NGN\n");
    }

    public function test_add_and_subtract(): void
    {
        $a = Money::of(1000, 'NGN');
        $b = Money::of(250, 'NGN');

        $this->assertTrue($a->add($b)->equals(Money::of(1250, 'NGN')));
        $this->assertTrue($a->subtract($b)->equals(Money::of(750, 'NGN')));
        $this->assertTrue($b->subtract($a)->isNegative());
    }

    public function test_currency_mismatch_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Money::of(100, 'NGN')->add(Money::of(100, 'GHS'));
    }

    public function test_percentage_in_basis_points_rounds_half_away_from_zero(): void
    {
        // 1.5% of 1001 kobo = 15.015 -> 15
        $this->assertSame(15, Money::of(1001, 'NGN')->percentageBps(150)->amount);
        // 1.5% of 1100 kobo = 16.5 -> 17
        $this->assertSame(17, Money::of(1100, 'NGN')->percentageBps(150)->amount);
        // -16.5 -> -17
        $this->assertSame(-17, Money::of(-1100, 'NGN')->percentageBps(150)->amount);
    }

    public function test_comparisons(): void
    {
        $this->assertTrue(Money::zero('NGN')->isZero());
        $this->assertTrue(Money::of(2, 'NGN')->greaterThan(Money::of(1, 'NGN')));
        $this->assertFalse(Money::of(1, 'NGN')->equals(Money::of(1, 'GHS')));
    }
}
