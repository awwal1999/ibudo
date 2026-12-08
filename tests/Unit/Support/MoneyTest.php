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

    public function test_from_decimal_parses_naira_strings(): void
    {
        $this->assertSame(120000000, Money::fromDecimal('1200000', 'NGN')->amount);
        $this->assertSame(120000050, Money::fromDecimal('1,200,000.5', 'NGN')->amount);
        $this->assertSame(9905, Money::fromDecimal(' 99.05 ', 'NGN')->amount);
        $this->assertSame('NGN', Money::fromDecimal('1', 'NGN')->currency);
        $this->assertSame(123400, Money::fromDecimal('1,234', 'NGN')->amount);
        $this->assertSame(Money::MAX_INPUT_AMOUNT, Money::fromDecimal('999,999,999,999.99', 'NGN')->amount);
        $this->assertSame(Money::MAX_INPUT_AMOUNT, Money::fromDecimal('999999999999.99', 'NGN')->amount);
        $this->assertSame(1234500, Money::fromDecimal('12345', 'NGN')->amount);
    }

    public function test_from_decimal_rejects_bad_input(): void
    {
        $bad = [
            '', 'abc', '1.234', '-5', '1e5', '12.', '1,5', '1,2,3', '1 000', '12,34.00', '.5', '1234567890123456',
            '1,000,000,000,000', '1000000000000', '999,999,999,999,999',
        ];

        foreach ($bad as $value) {
            try {
                Money::fromDecimal($value, 'NGN');
                $this->fail("Accepted [{$value}]");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_to_decimal_string_handles_int_min(): void
    {
        $this->assertSame('-92233720368547758.08', Money::of(PHP_INT_MIN, 'NGN')->toDecimalString());
        $this->assertSame('-0.05', Money::of(-5, 'NGN')->toDecimalString());
        $this->assertSame('0.00', Money::of(0, 'NGN')->toDecimalString());
    }

    public function test_to_decimal_string(): void
    {
        $this->assertSame('1200000.50', Money::of(120000050, 'NGN')->toDecimalString());
        $this->assertSame('0.05', Money::of(5, 'NGN')->toDecimalString());
        $this->assertSame('-1.00', Money::of(-100, 'NGN')->toDecimalString());
    }

    public function test_json_serializes_to_amount_and_currency(): void
    {
        $this->assertSame('{"amount":150,"currency":"NGN"}', json_encode(Money::of(150, 'NGN')));
    }
}
