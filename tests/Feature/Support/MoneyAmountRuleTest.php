<?php

namespace Tests\Feature\Support;

use App\Support\Rules\MoneyAmount;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class MoneyAmountRuleTest extends TestCase
{
    private function errorFor(mixed $value, string $label = 'Amount'): ?string
    {
        $validator = Validator::make(['amount' => $value], ['amount' => [new MoneyAmount($label)]]);

        return $validator->errors()->first('amount') ?: null;
    }

    public function test_accepts_valid_amounts(): void
    {
        $this->assertNull($this->errorFor('1,200,000'));
        $this->assertNull($this->errorFor('0.01'));
        $this->assertNull($this->errorFor('999,999,999,999.99'));
    }

    public function test_rejects_bad_format_zero_and_too_large(): void
    {
        $this->assertSame('Enter an amount in naira, e.g. 1,200,000 or 1200000.50.', $this->errorFor('abc'));
        $this->assertSame('Enter an amount in naira, e.g. 1,200,000 or 1200000.50.', $this->errorFor(['1']));
        $this->assertSame('Rent must be more than zero.', $this->errorFor('0', 'Rent'));
        $this->assertSame('Amount cannot be more than ₦999,999,999,999.99.', $this->errorFor('1,000,000,000,000'));
        $this->assertSame('Amount cannot be more than ₦999,999,999,999.99.', $this->errorFor('1000000000000.50'));
    }
}
