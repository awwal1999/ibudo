<?php

namespace App\Modules\Billing\Schedule;

use Carbon\CarbonImmutable;

final readonly class BillingPeriod
{
    public function __construct(
        public CarbonImmutable $start,
        public CarbonImmutable $end,
    ) {}
}
