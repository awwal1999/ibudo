<?php

namespace Tests\Feature\Tenancy;

use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Models\Lease;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class SyncLeaseStatusesTest extends TestCase
{
    use RefreshDatabase;

    public function test_expired_leases_end_and_due_upcoming_leases_activate(): void
    {
        $this->travelTo(Carbon::parse('2027-01-15 10:00:00', 'Africa/Lagos'));
        $expired = Lease::factory()->create(['starts_on' => '2026-01-01', 'ends_on' => '2027-01-14', 'status' => LeaseStatus::Active]);
        $due = Lease::factory()->for($expired->unit)->for($expired->tenant)->create([
            'starts_on' => '2027-01-15', 'ends_on' => '2028-01-14', 'status' => LeaseStatus::Upcoming,
        ]);
        $future = Lease::factory()->create(['starts_on' => '2027-03-01', 'ends_on' => '2028-02-28', 'status' => LeaseStatus::Upcoming]);

        $this->artisan('leases:sync-statuses')->assertSuccessful();

        $this->assertSame(LeaseStatus::Ended, $expired->fresh()->status);
        $this->assertNotNull($expired->fresh()->ended_at);
        $this->assertSame(LeaseStatus::Active, $due->fresh()->status);
        $this->assertSame(LeaseStatus::Upcoming, $future->fresh()->status);
    }

    public function test_command_is_scheduled_daily(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains((string) $e->command, 'leases:sync-statuses'));

        $this->assertNotNull($event);
        $this->assertSame('5 0 * * *', $event->expression);
        $this->assertSame('Africa/Lagos', $event->timezone);
    }

    public function test_lease_with_a_last_day_ends_the_day_after_it(): void
    {
        $this->travelTo(Carbon::parse('2027-02-01 00:05:00', 'Africa/Lagos'));
        $lastDayYesterday = Lease::factory()->create(['terminated_on' => '2027-01-31', 'status' => LeaseStatus::Active]);
        $lastDayToday = Lease::factory()->create(['terminated_on' => '2027-02-01', 'status' => LeaseStatus::Active]);

        $this->artisan('leases:sync-statuses')->assertSuccessful();

        $this->assertSame(LeaseStatus::Ended, $lastDayYesterday->fresh()?->status);
        $this->assertSame(LeaseStatus::Active, $lastDayToday->fresh()?->status);
    }
}
