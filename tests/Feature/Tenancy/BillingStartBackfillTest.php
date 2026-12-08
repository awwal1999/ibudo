<?php

namespace Tests\Feature\Tenancy;

use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Actions\EndLease;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Models\Lease;
use Carbon\CarbonImmutable;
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
        $endedOnStart = Lease::factory()->create(['starts_on' => '2026-05-01', 'ends_on' => '2027-04-30', 'status' => LeaseStatus::Ended, 'ended_at' => '2026-05-01 09:00:00']);
        // Not yet activated by leases:sync-statuses although it already started.
        $staleUpcoming = Lease::factory()->create(['starts_on' => '2026-12-01', 'ends_on' => '2027-11-30', 'period' => LeasePeriod::Monthly, 'status' => LeaseStatus::Upcoming]);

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
        // Ended on D under the old rules meant vacant from D: the last day is D - 1.
        $this->assertSame('2026-06-09', $endedEarly->fresh()?->terminated_on?->toDateString());
        $this->assertSame('2027-02-28', $endedBeforeStart->fresh()?->terminated_on?->toDateString());
        $this->assertTrue($endedBeforeStart->fresh()?->isCancelled());
        $this->assertSame('2026-04-30', $endedOnStart->fresh()?->terminated_on?->toDateString());
        $this->assertTrue($endedOnStart->fresh()?->isCancelled());
        $this->assertSame('2027-02-01', $staleUpcoming->fresh()?->billing_starts_on->toDateString());
    }

    public function test_lease_started_on_the_day_a_legacy_lease_was_ended_stays_manageable(): void
    {
        $this->travelTo(Carbon::parse('2027-01-15 10:00:00', 'Africa/Lagos'));
        $unit = Unit::factory()->create();
        // Legacy A was ended on 2026-09-01 (Lagos) and B was let from that same day.
        $legacy = Lease::factory()->for($unit)->create(['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'status' => LeaseStatus::Ended, 'ended_at' => '2026-09-01 08:00:00']);
        $next = Lease::factory()->for($unit)->create(['starts_on' => '2026-09-01', 'ends_on' => '2027-08-31', 'status' => LeaseStatus::Active]);

        /** @var Migration $migration */
        $migration = require database_path('migrations/2026_12_08_000010_add_billing_dates_to_leases_table.php');
        $migration->down();
        $migration->up();

        $this->assertSame('2026-08-31', $legacy->fresh()?->terminated_on?->toDateString());

        $endLease = app(EndLease::class);
        $endLease->handle($next, CarbonImmutable::parse('2027-05-31'));
        $this->assertSame('2027-05-31', $next->terminated_on?->toDateString());
        $endLease->handle($next, CarbonImmutable::parse('2027-06-30'));
        $this->assertSame('2027-06-30', $next->terminated_on?->toDateString());
        $endLease->handle($next, null);
        $this->assertNull($next->terminated_on);
        $this->assertSame(LeaseStatus::Active, $next->status);
    }
}
