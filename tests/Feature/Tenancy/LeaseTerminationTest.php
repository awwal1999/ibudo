<?php

namespace Tests\Feature\Tenancy;

use App\Modules\Admin\Models\AuditLog;
use App\Modules\Billing\Actions\GenerateInvoices;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\ManagerScope;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Events\LeaseCreated;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\CreatesLandlords;
use Tests\Concerns\CreatesManagers;
use Tests\TestCase;

class LeaseTerminationTest extends TestCase
{
    use CreatesLandlords, CreatesManagers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-15 10:00:00', 'Africa/Lagos'));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function lease(array $attributes = []): Lease
    {
        $landlord = $this->createLandlord();
        $unit = Unit::factory()->for(Property::factory()->for($landlord))->create();

        return Lease::factory()->for($unit)->for(Tenant::factory()->for($landlord))->create($attributes);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(Lease $lease, array $overrides = []): array
    {
        return array_merge([
            'unit_id' => $lease->unit_id,
            'tenant_id' => $lease->tenant_id,
            'starts_on' => '2027-03-01',
            'ends_on' => '2028-02-29',
            'period' => 'annual',
            'rent' => '1,000,000',
        ], $overrides);
    }

    public function test_ending_defaults_the_last_day_to_today_and_the_lease_ends_after_it(): void
    {
        $lease = $this->lease();

        $this->actingAs($lease->tenant->landlord->owner)->post(route('leases.end', $lease))->assertSessionHasNoErrors();

        $lease->refresh();
        $this->assertSame(LeaseStatus::Active, $lease->status);
        $this->assertSame('2027-01-15', $lease->terminated_on?->toDateString());
        $this->assertSame('2027-01-15', $lease->lastDay()->toDateString());

        $this->travelTo(Carbon::parse('2027-01-16 00:05:00', 'Africa/Lagos'));
        $this->artisan('leases:sync-statuses')->assertSuccessful();
        $this->assertSame(LeaseStatus::Ended, $lease->fresh()?->status);
    }

    public function test_future_last_day_keeps_the_lease_active_and_a_past_one_ends_it_now(): void
    {
        $future = $this->lease();
        $this->actingAs($future->tenant->landlord->owner)
            ->post(route('leases.end', $future), ['terminated_on' => '2027-03-31'])
            ->assertSessionHasNoErrors();
        $this->assertSame('2027-03-31', $future->fresh()?->terminated_on?->toDateString());
        $this->assertSame(LeaseStatus::Active, $future->fresh()?->status);

        $past = $this->lease();
        $this->actingAs($past->tenant->landlord->owner)
            ->post(route('leases.end', $past), ['terminated_on' => '2027-01-10'])
            ->assertSessionHasNoErrors();
        $this->assertSame(LeaseStatus::Ended, $past->fresh()?->status);
        $this->assertNotNull($past->fresh()?->ended_at);
    }

    public function test_last_day_must_fall_within_the_lease(): void
    {
        $lease = $this->lease();
        $owner = $lease->tenant->landlord->owner;

        $this->actingAs($owner)->post(route('leases.end', $lease), ['terminated_on' => '2026-12-31'])
            ->assertSessionHasErrors(['terminated_on' => 'The last day cannot be before the lease starts.']);
        $this->actingAs($owner)->post(route('leases.end', $lease), ['terminated_on' => '2028-01-01'])
            ->assertSessionHasErrors(['terminated_on' => 'The last day cannot be after the lease ends.']);
        $this->actingAs($owner)->post(route('leases.end', $lease), ['terminated_on' => 'soon'])
            ->assertSessionHasErrors('terminated_on');

        $this->assertSame(LeaseStatus::Active, $lease->fresh()?->status);
        $this->assertNull($lease->fresh()?->terminated_on);
    }

    public function test_an_upcoming_lease_cannot_be_ended(): void
    {
        $lease = $this->lease(['starts_on' => '2027-03-01', 'ends_on' => '2027-12-31', 'status' => LeaseStatus::Upcoming]);

        $this->actingAs($lease->tenant->landlord->owner)->post(route('leases.end', $lease))
            ->assertSessionHasErrors(['lease' => 'Cancel an upcoming lease instead of ending it.']);

        $this->assertNull($lease->fresh()?->terminated_on);
        $this->actingAs($lease->tenant->landlord->owner)->get(route('tenants.show', $lease->tenant))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('leases.0.can_end', false)->where('leases.0.can_change_last_day', false));
    }

    public function test_last_day_can_be_changed_or_cleared_while_the_lease_is_active(): void
    {
        $lease = $this->lease(['period' => LeasePeriod::Monthly]);
        $landlord = $lease->tenant->landlord;
        $landlord->forceFill(['invoice_lead_days' => 60])->save();
        $manager = $this->createManager($landlord, ManagerScope::All, [LandlordPermission::TenantsView, LandlordPermission::LeasesManage])->manager;

        $this->actingAs($manager)->post(route('leases.end', $lease), ['terminated_on' => '2027-03-31'])->assertSessionHasNoErrors();

        // Moving it earlier before generating: billing stops at the new last day (March is excluded).
        $this->actingAs($manager)->post(route('leases.end', $lease), ['terminated_on' => '2027-02-28'])->assertSessionHasNoErrors();
        $this->assertSame('2027-02-28', $lease->fresh()?->terminated_on?->toDateString());
        $this->assertSame(LeaseStatus::Active, $lease->fresh()?->status);
        app(GenerateInvoices::class)->handle($lease);
        $this->assertSame(
            ['2027-01-01', '2027-02-01'],
            Invoice::where('lease_id', $lease->id)->orderBy('period_start')->get()->map(fn (Invoice $invoice) => $invoice->period_start?->toDateString())->all(),
        );
        $log = AuditLog::query()->where('action', 'lease.last_day_changed')->firstOrFail();
        $this->assertSame(['status' => 'active', 'terminated_on' => '2027-03-31'], $log->before);
        $this->assertSame(['status' => 'active', 'terminated_on' => '2027-02-28'], $log->after);

        $this->actingAs($manager)->post(route('leases.end', $lease), ['terminated_on' => '2027-01-10'])
            ->assertSessionHasErrors(['lease' => 'A new last day cannot be in the past.']);

        $this->actingAs($manager)->post(route('leases.end', $lease), ['undo' => '1'])->assertSessionHasNoErrors();
        $this->assertNull($lease->fresh()?->terminated_on);
        $this->assertSame(LeaseStatus::Active, $lease->fresh()?->status);

        // Clearing it bills to ends_on again (March and April now); already-issued periods are not re-billed.
        $this->travelTo(Carbon::parse('2027-02-15 00:10:00', 'Africa/Lagos'));
        app(GenerateInvoices::class)->handle($lease);
        $this->assertSame(
            ['2027-01-01', '2027-02-01', '2027-03-01', '2027-04-01'],
            Invoice::where('lease_id', $lease->id)->orderBy('period_start')->get()->map(fn (Invoice $invoice) => $invoice->period_start?->toDateString())->all(),
        );

        $this->actingAs($manager)->post(route('leases.end', $lease), ['undo' => '1'])
            ->assertSessionHasErrors(['lease' => 'This lease has no last day to undo.']);
    }

    public function test_moving_or_clearing_the_last_day_respects_the_next_lease(): void
    {
        $lease = $this->lease();
        $owner = $lease->tenant->landlord->owner;
        $this->actingAs($owner)->post(route('leases.end', $lease), ['terminated_on' => '2027-03-31'])->assertSessionHasNoErrors();
        $this->actingAs($owner)->post(route('leases.store'), $this->payload($lease, ['starts_on' => '2027-04-01', 'ends_on' => '2028-03-31']))
            ->assertSessionHasNoErrors();

        $this->actingAs($owner)->post(route('leases.end', $lease), ['undo' => '1'])
            ->assertSessionHasErrors(['lease' => 'This unit already has a lease in that period.']);
        $this->actingAs($owner)->post(route('leases.end', $lease), ['terminated_on' => '2027-04-15'])
            ->assertSessionHasErrors(['lease' => 'This unit already has a lease in that period.']);
        $this->actingAs($owner)->post(route('leases.end', $lease), ['terminated_on' => '2027-03-20'])
            ->assertSessionHasNoErrors();
    }

    public function test_last_day_blocks_new_leases_through_that_day_inclusive(): void
    {
        $lease = $this->lease();
        $owner = $lease->tenant->landlord->owner;
        $this->actingAs($owner)->post(route('leases.end', $lease), ['terminated_on' => '2027-02-28'])->assertSessionHasNoErrors();

        $this->actingAs($owner)->post(route('leases.store'), $this->payload($lease, ['starts_on' => '2027-02-28', 'ends_on' => '2028-02-27']))
            ->assertSessionHasErrors(['starts_on' => 'This unit already has a lease in that period.']);
        $this->actingAs($owner)->post(route('leases.store'), $this->payload($lease))
            ->assertSessionHasNoErrors();

        $this->assertSame(2, Lease::where('unit_id', $lease->unit_id)->count());
    }

    public function test_backdated_lease_cannot_overlap_a_naturally_ended_lease(): void
    {
        $lease = $this->lease(['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'status' => LeaseStatus::Ended]);

        $this->actingAs($lease->tenant->landlord->owner)
            ->post(route('leases.store'), $this->payload($lease, ['starts_on' => '2026-06-01', 'ends_on' => '2027-05-31', 'billing_start' => 'lease_start']))
            ->assertSessionHasErrors('starts_on');
    }

    public function test_billing_start_is_a_period_boundary_computed_from_the_choice(): void
    {
        $cases = [
            // [starts_on, ends_on, period, billing_start, expected billing_starts_on]; today is 2027-01-15.
            ['2026-07-01', '2027-06-30', 'monthly', 'lease_start', '2026-07-01'],
            ['2026-06-01', '2027-05-31', 'monthly', 'current_period', '2027-01-01'],
            ['2026-06-01', '2027-05-31', 'monthly', 'next_period', '2027-02-01'],
            ['2026-12-15', '2027-12-14', 'monthly', 'current_period', '2027-01-15'],
            ['2026-12-15', '2027-12-14', 'monthly', 'next_period', '2027-02-15'],
            ['2026-10-01', '2027-09-30', 'quarterly', 'current_period', '2027-01-01'],
            ['2026-10-01', '2027-09-30', 'quarterly', 'next_period', '2027-04-01'],
            ['2027-04-01', '2028-03-31', 'annual', null, '2027-04-01'],
            ['2027-04-01', '2028-03-31', 'annual', 'lease_start', '2027-04-01'],
        ];

        foreach ($cases as [$startsOn, $endsOn, $period, $choice, $expected]) {
            $existing = $this->lease(['starts_on' => '2025-01-01', 'ends_on' => '2025-12-31', 'status' => LeaseStatus::Ended]);
            $payload = ['starts_on' => $startsOn, 'ends_on' => $endsOn, 'period' => $period];
            if ($choice !== null) {
                $payload['billing_start'] = $choice;
            }

            $this->actingAs($existing->tenant->landlord->owner)
                ->post(route('leases.store'), $this->payload($existing, $payload))
                ->assertSessionHasNoErrors();

            $lease = Lease::where('unit_id', $existing->unit_id)->where('starts_on', $startsOn)->firstOrFail();
            $this->assertSame($expected, $lease->billing_starts_on->toDateString(), "{$startsOn} {$period} {$choice}");
            $this->assertTrue($lease->period->isPeriodStart($lease->starts_on, $lease->billing_starts_on));
        }

        $existing = $this->lease(['starts_on' => '2025-01-01', 'ends_on' => '2025-12-31', 'status' => LeaseStatus::Ended]);
        $owner = $existing->tenant->landlord->owner;

        // A lease that already started must state explicitly whether its current period is billed.
        $this->actingAs($owner)
            ->post(route('leases.store'), $this->payload($existing, ['starts_on' => '2026-06-01', 'ends_on' => '2027-05-31', 'period' => 'monthly']))
            ->assertSessionHasErrors(['billing_start' => 'Choose which rent periods to bill.']);
        $this->actingAs($owner)
            ->post(route('leases.store'), $this->payload($existing, ['billing_start' => '2027-01-15']))
            ->assertSessionHasErrors('billing_start');

        // Upcoming leases (the payload starts 2027-03-01) are only billed from their start.
        foreach (['current_period', 'next_period'] as $choice) {
            $this->actingAs($owner)
                ->post(route('leases.store'), $this->payload($existing, ['billing_start' => $choice]))
                ->assertSessionHasErrors(['billing_start' => 'A lease that has not started yet is billed from its start.']);
        }
        $this->assertSame(1, Lease::where('unit_id', $existing->unit_id)->count());
    }

    public function test_period_boundary_helpers(): void
    {
        $startsOn = CarbonImmutable::parse('2027-01-31');

        $this->assertSame('2027-02-28', LeasePeriod::Monthly->firstStartAfter($startsOn, CarbonImmutable::parse('2027-02-10'))->toDateString());
        $this->assertSame('2027-03-31', LeasePeriod::Monthly->firstStartAfter($startsOn, CarbonImmutable::parse('2027-02-28'))->toDateString());
        $this->assertSame('2027-01-31', LeasePeriod::Monthly->firstStartAfter($startsOn, CarbonImmutable::parse('2027-01-01'))->toDateString());
        $this->assertSame('2027-02-28', LeasePeriod::Monthly->currentStart($startsOn, CarbonImmutable::parse('2027-03-30'))->toDateString());
        $this->assertSame('2027-03-31', LeasePeriod::Monthly->currentStart($startsOn, CarbonImmutable::parse('2027-03-31'))->toDateString());
        $this->assertSame('2027-01-31', LeasePeriod::Monthly->currentStart($startsOn, CarbonImmutable::parse('2026-12-01'))->toDateString());
        $this->assertTrue(LeasePeriod::Monthly->isPeriodStart($startsOn, CarbonImmutable::parse('2027-04-30')));
        $this->assertFalse(LeasePeriod::Monthly->isPeriodStart($startsOn, CarbonImmutable::parse('2027-04-29')));
        $this->assertFalse(LeasePeriod::Annual->isPeriodStart($startsOn, CarbonImmutable::parse('2027-02-28')));
    }

    public function test_lease_created_event_is_dispatched(): void
    {
        Event::fake([LeaseCreated::class]);
        $existing = $this->lease(['starts_on' => '2025-01-01', 'ends_on' => '2025-12-31', 'status' => LeaseStatus::Ended]);

        $this->actingAs($existing->tenant->landlord->owner)->post(route('leases.store'), $this->payload($existing))
            ->assertSessionHasNoErrors();

        $created = Lease::where('starts_on', '2027-03-01')->firstOrFail();
        Event::assertDispatched(LeaseCreated::class, fn (LeaseCreated $event) => $event->lease->is($created));
    }

    public function test_tenant_page_offers_end_and_change_actions(): void
    {
        $lease = $this->lease();
        $owner = $lease->tenant->landlord->owner;

        $this->actingAs($owner)->get(route('tenants.show', $lease->tenant))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('leases.0.default_last_day', '2027-01-15')
                ->where('leases.0.terminated_on', null)
                ->where('leases.0.can_end', true)
                ->where('leases.0.can_change_last_day', false));

        $this->actingAs($owner)->post(route('leases.end', $lease), ['terminated_on' => '2027-03-31']);

        $this->actingAs($owner)->get(route('tenants.show', $lease->tenant))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('leases.0.terminated_on', '2027-03-31')
                ->where('leases.0.can_end', false)
                ->where('leases.0.can_change_last_day', true)
                ->where('leases.0.min_last_day', '2027-01-15'));
    }

    public function test_setting_the_same_last_day_again_changes_nothing(): void
    {
        $lease = $this->lease();
        // Owner lease writes are not audited (ManagerAudit), so act as a manager.
        $owner = $this->createManager($lease->tenant->landlord, ManagerScope::All, [LandlordPermission::TenantsView, LandlordPermission::LeasesManage])->manager;
        $this->actingAs($owner)->post(route('leases.end', $lease), ['terminated_on' => '2027-03-31'])->assertSessionHasNoErrors();

        $this->actingAs($owner)->post(route('leases.end', $lease), ['terminated_on' => '2027-03-31'])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast', ['type' => 'info', 'message' => 'Nothing changed.']);

        $this->assertSame('2027-03-31', $lease->fresh()?->terminated_on?->toDateString());
        $this->assertSame(1, AuditLog::query()->where('subject_id', $lease->id)->where('action', 'like', 'lease.%')->count());
    }

    public function test_undoing_the_end_is_audited_as_end_undone(): void
    {
        $lease = $this->lease();
        // Owner lease writes are not audited (ManagerAudit), so act as a manager.
        $owner = $this->createManager($lease->tenant->landlord, ManagerScope::All, [LandlordPermission::TenantsView, LandlordPermission::LeasesManage])->manager;
        $this->actingAs($owner)->post(route('leases.end', $lease), ['terminated_on' => '2027-03-31'])->assertSessionHasNoErrors();

        $this->actingAs($owner)->post(route('leases.end', $lease), ['undo' => '1'])->assertSessionHasNoErrors();

        $log = AuditLog::query()->where('action', 'lease.end_undone')->firstOrFail();
        $this->assertSame(['status' => 'active', 'terminated_on' => '2027-03-31'], $log->before);
        $this->assertSame(['status' => 'active', 'terminated_on' => null], $log->after);
        $this->assertSame(0, AuditLog::query()->where('action', 'lease.last_day_changed')->count());
    }

    public function test_billing_start_with_nothing_left_to_bill_creates_an_unbilled_lease(): void
    {
        $cases = [
            // Today is 2027-01-15: the next monthly period (2027-02-01) is after the lease ends.
            ['2026-02-01', '2027-01-31', 'next_period', '2027-02-01'],
            // The lease already ended; its "current period" start is after its end.
            ['2026-01-01', '2026-06-30', 'current_period', '2027-01-01'],
        ];

        foreach ($cases as [$startsOn, $endsOn, $choice, $billingStartsOn]) {
            $existing = $this->lease(['starts_on' => '2025-01-01', 'ends_on' => '2025-12-31', 'status' => LeaseStatus::Ended]);

            $this->actingAs($existing->tenant->landlord->owner)
                ->post(route('leases.store'), $this->payload($existing, ['starts_on' => $startsOn, 'ends_on' => $endsOn, 'period' => 'monthly', 'billing_start' => $choice]))
                ->assertSessionHasNoErrors()
                ->assertInertiaFlash('toast', ['type' => 'info', 'message' => 'Lease added. Nothing left to bill on it.']);

            $created = Lease::where('unit_id', $existing->unit_id)->where('starts_on', $startsOn)->firstOrFail();
            $this->assertSame($billingStartsOn, $created->billing_starts_on->toDateString());
            $this->assertSame(0, Invoice::where('lease_id', $created->id)->count());
        }
    }
}
