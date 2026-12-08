<?php

namespace App\Modules\Billing\Schedule;

use App\Modules\Tenancy\Models\Lease;

final class LeaseSchedule
{
    /** Defensive cap until lease date sanity limits land (100 years of monthly periods). */
    private const MAX_PERIODS = 1200;

    /**
     * Billable periods of the lease, in order. Period k starts at starts_on + k periods (computed from starts_on,
     * so month-end starts never drift) and ends the day before the next start, capped at ends_on. No period
     * starts after the tenant's inclusive last day (terminated_on, else ends_on); periods starting before
     * billing_starts_on (always a period boundary) are skipped.
     *
     * @return list<BillingPeriod>
     */
    public function periods(Lease $lease): array
    {
        $months = $lease->period->months();
        $lastDay = $lease->lastDay()->toDateString();
        $endsOn = $lease->ends_on->toDateString();
        $billingStartsOn = $lease->billing_starts_on->toDateString();
        $periods = [];

        for ($k = 0; $k < self::MAX_PERIODS; $k++) {
            $start = $lease->starts_on->addMonthsNoOverflow($k * $months);

            if ($start->toDateString() > $lastDay) {
                break;
            }

            $end = $lease->starts_on->addMonthsNoOverflow(($k + 1) * $months)->subDay();

            if ($end->toDateString() > $endsOn) {
                $end = $lease->ends_on;
            }

            if ($start->toDateString() < $billingStartsOn) {
                continue;
            }

            $periods[] = new BillingPeriod($start, $end);
        }

        return $periods;
    }
}
