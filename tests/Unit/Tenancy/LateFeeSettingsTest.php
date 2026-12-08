<?php

namespace Tests\Unit\Tenancy;

use App\Modules\Tenancy\Data\LateFeeSettings;
use App\Modules\Tenancy\Enums\LateFeeType;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class LateFeeSettingsTest extends TestCase
{
    public function test_percentages_become_basis_points_without_floats(): void
    {
        $this->assertSame(525, LateFeeSettings::percentToBps('5.25'));
        $this->assertSame(550, LateFeeSettings::percentToBps('5.5'));
        $this->assertSame(500, LateFeeSettings::percentToBps('5'));
        $this->assertSame(1, LateFeeSettings::percentToBps('0.01'));
        $this->assertSame(10_000, LateFeeSettings::percentToBps('100'));
        $this->assertSame(29, LateFeeSettings::percentToBps('0.29'));
    }

    public function test_bad_percentages_are_rejected(): void
    {
        foreach (['5.255', '-1', '1,5', 'abc', '', '1000'] as $input) {
            try {
                LateFeeSettings::percentToBps($input);
                $this->fail("Accepted [{$input}].");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_basis_points_read_back_as_short_percentages(): void
    {
        $this->assertSame('5.25', LateFeeSettings::bpsToPercent(525));
        $this->assertSame('5.5', LateFeeSettings::bpsToPercent(550));
        $this->assertSame('5', LateFeeSettings::bpsToPercent(500));
        $this->assertSame('0.01', LateFeeSettings::bpsToPercent(1));
        $this->assertSame('100', LateFeeSettings::bpsToPercent(10_000));
    }

    public function test_input_is_parsed_per_type(): void
    {
        $flat = LateFeeSettings::fromInput(['late_fee_type' => 'flat', 'late_fee_amount' => '5,000', 'late_fee_grace_days' => '3', 'late_fee_recurring' => '1'], 'NGN');
        $percent = LateFeeSettings::fromInput(['late_fee_type' => 'percent', 'late_fee_percent' => '5.25'], 'NGN');

        $this->assertEquals(new LateFeeSettings(LateFeeType::Flat, 500_000, 3, true), $flat);
        $this->assertEquals(new LateFeeSettings(LateFeeType::Percent, 525, 0, false), $percent);
        $this->assertTrue(LateFeeSettings::fromInput([], 'NGN')->equals(LateFeeSettings::none()));
        $this->assertTrue(LateFeeSettings::fromInput(['late_fee_type' => 'none', 'late_fee_grace_days' => '9'], 'NGN')->equals(LateFeeSettings::none()));
        $this->assertFalse($flat->equals($percent));
    }

    public function test_props_and_audit_shapes(): void
    {
        $flat = new LateFeeSettings(LateFeeType::Flat, 500_000, 3, true);
        $props = $flat->toProps('NGN');

        $this->assertSame('flat', $props['type']);
        $this->assertSame('Fixed amount', $props['type_label']);
        $this->assertSame(500_000, $props['amount']?->amount);
        $this->assertSame('5000.00', $props['amount_input']);
        $this->assertNull($props['percent']);
        $this->assertSame(['type' => 'flat', 'value' => 500_000, 'grace_days' => 3, 'recurring' => true], $flat->toAudit());
        $this->assertSame('5.25', (new LateFeeSettings(LateFeeType::Percent, 525, 0, false))->toProps('NGN')['percent']);
    }

    public function test_inconsistent_settings_cannot_be_built(): void
    {
        $invalid = [
            fn () => new LateFeeSettings(LateFeeType::None, 100, 0, false),
            fn () => new LateFeeSettings(LateFeeType::None, null, 3, false),
            fn () => new LateFeeSettings(LateFeeType::Flat, null, 0, false),
            fn () => new LateFeeSettings(LateFeeType::Flat, 0, 0, false),
            fn () => new LateFeeSettings(LateFeeType::Percent, 10_001, 0, false),
            fn () => new LateFeeSettings(LateFeeType::Flat, 100, 61, false),
            fn () => new LateFeeSettings(LateFeeType::Flat, 100, -1, false),
        ];

        foreach ($invalid as $i => $build) {
            try {
                $build();
                $this->fail("Case {$i} was accepted.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
