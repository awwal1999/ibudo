<?php

namespace Tests\Feature\Tenancy;

use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Models\Lease;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class BillingStartBackfillTest extends TestCase
{
    use RefreshDatabase;

    public function test_existing_leases_get_a_billing_start_and_last_day(): void
    {
        $this->travelTo(Carbon::parse('2027-01-15 10:00:00', 'Africa/Lagos'));
        $monthly = Lease::factory()->create(['starts_on' => '2026-03-01', 'ends_on' => '2027-02-28', 'period' => LeasePeriod::Monthly, 'status' => LeaseStatus::Active]);
        $quarterly = Lease::factory()->create(['starts_on' => '2026-11-10', 'ends_on' => '2027-11-09', 'period' => LeasePeriod::Quarterly, 'status' => LeaseStatus::Active]);
        $upcoming = Lease::factory()->create(['starts_on' => '2027-03-01', 'ends_on' => '2028-02-29', 'status' => LeaseStatus::Upcoming]);
        $ended = Lease::factory()->create(['starts_on' => '2025-01-01', 'ends_on' => '2025-12-31', 'status' => LeaseStatus::Ended, 'ended_at' => '2026-01-01 00:00:00']);
        $endedEarly = Lease::factory()->create(['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'status' => LeaseStatus::Ended, 'ended_at' => '2026-06-10 12:00:00']);
        $endedBeforeStart = Lease::factory()->create(['starts_on' => '2027-03-01', 'ends_on' => '2028-02-29', 'status' => LeaseStatus::Ended, 'ended_at' => '2027-01-10 12:00:00']);

        /** @var Migration $migration */
        $migration = require database_path('migrations/2026_12_08_000010_add_billing_dates_to_leases_table.php');
        $migration->down();
        $migration->up();

        // Active leases bill from the next period start after today (rent is due in advance).
        $this->assertSame('2027-02-01', $monthly->fresh()?->billing_starts_on->toDateString());
        $this->assertSame('2027-02-10', $quarterly->fresh()?->billing_starts_on->toDateString());
        $this->assertSame('2027-03-01', $upcoming->fresh()?->billing_starts_on->toDateString());
        $this->assertSame('2025-01-01', $ended->fresh()?->billing_starts_on->toDateString());
        $this->assertNull($ended->fresh()?->terminated_on);
        $this->assertSame('2026-06-10', $endedEarly->fresh()?->terminated_on?->toDateString());
        $this->assertSame('2027-02-28', $endedBeforeStart->fresh()?->terminated_on?->toDateString());
        $this->assertTrue($endedBeforeStart->fresh()?->isCancelled());
    }
}
