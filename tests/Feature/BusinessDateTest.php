<?php

namespace Tests\Feature;

use App\Support\BusinessDate;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class BusinessDateTest extends TestCase
{
    public function test_today_uses_lagos_timezone(): void
    {
        // 23:30 UTC on Jan 14 is 00:30 on Jan 15 in Lagos (UTC+1).
        $this->travelTo(Carbon::parse('2027-01-14 23:30:00', 'UTC'));

        $this->assertSame('2027-01-15', BusinessDate::today()->toDateString());
        $this->assertSame('00:00:00', BusinessDate::today()->format('H:i:s'));
    }
}
