<?php

namespace Tests\Feature\Billing;

use App\Modules\Billing\Schedule\BillingPeriod;
use App\Modules\Billing\Schedule\LeaseSchedule;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Money;
use Tests\TestCase;

class LeaseScheduleTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    private function lease(string $startsOn, string $endsOn, LeasePeriod $period, array $attributes = []): Lease
    {
        return (new Lease)->forceFill(array_merge([
            'starts_on' => $startsOn,
            'ends_on' => $endsOn,
            'period' => $period,
            'rent' => Money::of(100000, 'NGN'),
            'billing_starts_on' => $startsOn,
        ], $attributes));
    }

    /**
     * @return list<array{string, string}>
     */
    private function periods(Lease $lease): array
    {
        return array_map(
            fn (BillingPeriod $period) => [$period->start->toDateString(), $period->end->toDateString()],
            app(LeaseSchedule::class)->periods($lease),
        );
    }

    public function test_annual_lease_is_one_period(): void
    {
        $this->assertSame([['2027-01-01', '2027-12-31']], $this->periods($this->lease('2027-01-01', '2027-12-31', LeasePeriod::Annual)));
    }

    public function test_month_end_start_does_not_drift_and_last_period_is_cut_at_ends_on(): void
    {
        $periods = $this->periods($this->lease('2027-01-31', '2027-06-30', LeasePeriod::Monthly));

        $this->assertSame(['2027-01-31', '2027-02-27'], $periods[0]);
        $this->assertSame(['2027-02-28', '2027-03-30'], $periods[1]);
        $this->assertSame(['2027-03-31', '2027-04-29'], $periods[2]);
        $this->assertCount(6, $periods);
        $this->assertSame(['2027-06-30', '2027-06-30'], $periods[5]);
    }

    public function test_quarterly_and_biannual_periods(): void
    {
        $this->assertSame(
            [['2027-01-01', '2027-03-31'], ['2027-04-01', '2027-06-30'], ['2027-07-01', '2027-08-15']],
            $this->periods($this->lease('2027-01-01', '2027-08-15', LeasePeriod::Quarterly)),
        );

        $biannual = $this->periods($this->lease('2027-01-01', '2028-12-31', LeasePeriod::Biannual));
        $this->assertCount(4, $biannual);
        $this->assertSame(['2027-07-01', '2027-12-31'], $biannual[1]);
    }

    public function test_no_period_starts_after_the_inclusive_last_day(): void
    {
        $this->assertCount(2, $this->periods($this->lease('2027-01-01', '2027-12-31', LeasePeriod::Monthly, ['terminated_on' => '2027-02-28'])));
        // A period starting on the last day is billed (inclusive last day, no proration).
        $this->assertCount(3, $this->periods($this->lease('2027-01-01', '2027-12-31', LeasePeriod::Monthly, ['terminated_on' => '2027-03-01'])));
        // Cancelled lease: last day before the start, nothing billed.
        $this->assertSame([], $this->periods($this->lease('2027-01-01', '2027-12-31', LeasePeriod::Monthly, ['terminated_on' => '2026-12-31'])));
    }

    public function test_periods_that_start_before_billing_starts_are_skipped(): void
    {
        $periods = $this->periods($this->lease('2027-01-01', '2027-12-31', LeasePeriod::Monthly, ['billing_starts_on' => '2027-03-01']));

        $this->assertCount(10, $periods);
        $this->assertSame(['2027-03-01', '2027-03-31'], $periods[0]);
        $this->assertSame([], $this->periods($this->lease('2027-01-01', '2027-12-31', LeasePeriod::Annual, ['billing_starts_on' => '2028-01-01'])));
    }
}
