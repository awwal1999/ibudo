<?php

namespace Tests\Unit\Support;

use App\Support\Casts\MoneyCast;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class MoneyCastTest extends TestCase
{
    private function model(): Model
    {
        return new class extends Model {};
    }

    public function test_get_builds_money_from_two_columns(): void
    {
        $cast = new MoneyCast('rent_amount', 'currency');

        $money = $cast->get($this->model(), 'rent', null, ['rent_amount' => '150000', 'currency' => 'NGN']);

        $this->assertNotNull($money);
        $this->assertTrue($money->equals(Money::of(150000, 'NGN')));
    }

    public function test_get_returns_null_when_columns_missing(): void
    {
        $cast = new MoneyCast('rent_amount', 'currency');

        $this->assertNull($cast->get($this->model(), 'rent', null, []));
    }

    public function test_set_splits_money_into_columns(): void
    {
        $cast = new MoneyCast('rent_amount', 'currency');

        $this->assertSame(
            ['rent_amount' => 500, 'currency' => 'NGN'],
            $cast->set($this->model(), 'rent', Money::of(500, 'NGN'), []),
        );
    }

    public function test_set_rejects_non_money(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new MoneyCast('rent_amount', 'currency'))->set($this->model(), 'rent', 500, []);
    }
}
