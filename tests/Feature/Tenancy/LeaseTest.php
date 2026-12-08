<?php

namespace Tests\Feature\Tenancy;

use App\Modules\Portfolio\Models\Landlord;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\CreatesLandlords;
use Tests\TestCase;

class LeaseTest extends TestCase
{
    use CreatesLandlords, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-15 10:00:00', 'Africa/Lagos'));
    }

    /**
     * @return array{Landlord, Unit, Tenant}
     */
    private function setUpLandlord(): array
    {
        $landlord = $this->createLandlord();
        $unit = Unit::factory()->for(Property::factory()->for($landlord))->create();
        $tenant = Tenant::factory()->for($landlord)->create();

        return [$landlord, $unit, $tenant];
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Unit $unit, Tenant $tenant, array $overrides = []): array
    {
        return array_merge([
            'unit_id' => $unit->id,
            'tenant_id' => $tenant->id,
            'starts_on' => '2027-01-01',
            'ends_on' => '2027-12-31',
            'period' => 'annual',
            'rent' => '1,200,000.50',
            'billing_start' => 'lease_start',
        ], $overrides);
    }

    public function test_create_page_lists_own_units_and_tenants(): void
    {
        [$landlord, $unit, $tenant] = $this->setUpLandlord();
        Unit::factory()->create();
        Tenant::factory()->create();

        $this->actingAs($landlord->owner)->get(route('leases.create', ['unit_id' => $unit->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('leases/create')
                ->has('units', 1)
                ->has('tenants', 1)
                ->where('selectedUnitId', $unit->id)
                ->where('selectedTenantId', null));
    }

    public function test_landlord_creates_active_lease_with_parsed_rent(): void
    {
        [$landlord, $unit, $tenant] = $this->setUpLandlord();

        $this->actingAs($landlord->owner)->post(route('leases.store'), $this->payload($unit, $tenant))
            ->assertRedirect(route('tenants.show', $tenant));

        $lease = Lease::firstOrFail();
        $this->assertSame(LeaseStatus::Active, $lease->status);
        $this->assertSame(120000050, $lease->rent->amount);
        $this->assertSame('NGN', $lease->rent->currency);
        $this->assertSame($landlord->id, $lease->landlord_id);
    }

    public function test_future_lease_is_upcoming_and_past_lease_is_ended(): void
    {
        [$landlord, $unit, $tenant] = $this->setUpLandlord();
        $owner = $landlord->owner;

        $this->actingAs($owner)->post(route('leases.store'), $this->payload($unit, $tenant, [
            'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31',
        ]))->assertSessionHasNoErrors();
        $this->actingAs($owner)->post(route('leases.store'), $this->payload($unit, $tenant, [
            'starts_on' => '2027-02-01', 'ends_on' => '2028-01-31',
        ]))->assertSessionHasNoErrors();

        $this->assertSame(
            ['ended', 'upcoming'],
            Lease::orderBy('starts_on')->pluck('status')->map(fn (LeaseStatus $s) => $s->value)->all(),
        );
        $this->assertNotNull(Lease::orderBy('starts_on')->first()->ended_at);
    }

    public function test_stale_lease_is_ended_so_same_day_renewal_succeeds(): void
    {
        [$landlord, $unit, $tenant] = $this->setUpLandlord();
        $old = Lease::factory()->for($unit)->for($tenant)->create([
            'starts_on' => '2026-01-15', 'ends_on' => '2027-01-14', 'status' => LeaseStatus::Active,
        ]);

        $this->actingAs($landlord->owner)->post(route('leases.store'), $this->payload($unit, $tenant, [
            'starts_on' => '2027-01-15', 'ends_on' => '2028-01-14',
        ]))->assertSessionHasNoErrors();

        $this->assertSame(LeaseStatus::Ended, $old->fresh()->status);
        $this->assertNotNull($old->fresh()->ended_at);
        $this->assertSame(LeaseStatus::Active, Lease::where('starts_on', '2027-01-15')->first()->status);
    }

    public function test_overlapping_lease_is_rejected(): void
    {
        [$landlord, $unit, $tenant] = $this->setUpLandlord();
        $owner = $landlord->owner;

        $this->actingAs($owner)->post(route('leases.store'), $this->payload($unit, $tenant));
        $this->actingAs($owner)->post(route('leases.store'), $this->payload($unit, $tenant, [
            'starts_on' => '2027-06-01', 'ends_on' => '2028-05-31',
        ]))->assertSessionHasErrors('starts_on');

        $this->assertSame(1, Lease::count());
    }

    public function test_validation_errors(): void
    {
        [$landlord, $unit, $tenant] = $this->setUpLandlord();

        $this->actingAs($landlord->owner)->post(route('leases.store'), $this->payload($unit, $tenant, [
            'ends_on' => '2026-12-31', 'period' => 'weekly', 'rent' => '1,5',
        ]))->assertSessionHasErrors(['ends_on', 'period', 'rent']);
    }

    public function test_cannot_use_other_landlords_unit_or_tenant(): void
    {
        [$landlord, $unit, $tenant] = $this->setUpLandlord();
        $foreignUnit = Unit::factory()->create();
        $foreignTenant = Tenant::factory()->create();

        $this->actingAs($landlord->owner)->post(route('leases.store'), $this->payload($foreignUnit, $tenant))->assertNotFound();
        $this->actingAs($landlord->owner)->post(route('leases.store'), $this->payload($unit, $foreignTenant))->assertNotFound();
        $this->assertSame(0, Lease::count());
    }

    public function test_landlord_can_end_lease(): void
    {
        [$landlord, $unit, $tenant] = $this->setUpLandlord();
        $lease = Lease::factory()->for($unit)->for($tenant)->create();

        $this->actingAs($landlord->owner)->post(route('leases.end', $lease), ['terminated_on' => '2027-01-14'])->assertRedirect();

        $lease->refresh();
        $this->assertSame(LeaseStatus::Ended, $lease->status);
        $this->assertNotNull($lease->ended_at);
        $this->assertSame('2027-01-14', $lease->terminated_on?->toDateString());

        $this->actingAs($landlord->owner)->post(route('leases.end', $lease))->assertSessionHasErrors('lease');
    }

    /**
     * Upcoming leases are cancelled (Task 13), never ended.
     */
    public function test_upcoming_lease_can_be_ended(): void
    {
        [$landlord, $unit, $tenant] = $this->setUpLandlord();
        $lease = Lease::factory()->for($unit)->for($tenant)->create([
            'starts_on' => '2027-03-01', 'ends_on' => '2027-12-31', 'status' => LeaseStatus::Upcoming,
        ]);

        $this->actingAs($landlord->owner)->post(route('leases.end', $lease))
            ->assertSessionHasErrors(['lease' => 'Cancel an upcoming lease instead of ending it.']);

        $this->assertSame(LeaseStatus::Upcoming, $lease->fresh()->status);
        $this->assertNull($lease->fresh()->terminated_on);
    }

    /**
     * An early-ended lease occupies the unit up to and including its last day (terminated_on).
     */
    public function test_unit_can_be_leased_again_after_lease_ended_early(): void
    {
        [$landlord, $unit, $tenant] = $this->setUpLandlord();
        $lease = Lease::factory()->for($unit)->for($tenant)->create([
            'starts_on' => '2027-01-01', 'ends_on' => '2027-12-31', 'status' => LeaseStatus::Active,
        ]);

        $this->actingAs($landlord->owner)->post(route('leases.end', $lease), ['terminated_on' => '2027-01-14'])
            ->assertSessionHasNoErrors();

        $this->actingAs($landlord->owner)->post(route('leases.store'), $this->payload($unit, $tenant, [
            'starts_on' => '2027-01-15', 'ends_on' => '2028-01-14',
        ]))->assertSessionHasNoErrors();

        $this->assertSame(2, Lease::where('unit_id', $unit->id)->count());
        $this->assertSame(LeaseStatus::Active, Lease::where('starts_on', '2027-01-15')->first()->status);
    }

    public function test_cannot_end_other_landlords_lease(): void
    {
        [$landlord] = $this->setUpLandlord();
        $foreign = Lease::factory()->create();

        $this->actingAs($landlord->owner)->post(route('leases.end', $foreign))->assertForbidden();
    }

    public function test_database_allows_only_one_active_lease_per_unit(): void
    {
        $lease = Lease::factory()->create(['starts_on' => '2027-01-01', 'ends_on' => '2027-12-31']);

        $this->expectException(QueryException::class);

        Lease::factory()->for($lease->unit)->for($lease->tenant)->create([
            'starts_on' => '2028-01-01', 'ends_on' => '2028-12-31', 'status' => LeaseStatus::Active,
        ]);
    }

    public function test_unit_and_tenant_with_leases_cannot_be_deleted(): void
    {
        [$landlord, $unit, $tenant] = $this->setUpLandlord();
        Lease::factory()->for($unit)->for($tenant)->create();

        $this->actingAs($landlord->owner)->delete(route('units.destroy', $unit))->assertSessionHasErrors('unit');
        $this->actingAs($landlord->owner)->delete(route('tenants.destroy', $tenant))->assertSessionHasErrors('tenant');
        $this->assertModelExists($unit);
        $this->assertModelExists($tenant);
    }

    public function test_property_page_shows_occupancy_and_tenant_page_shows_leases(): void
    {
        [$landlord, $unit, $tenant] = $this->setUpLandlord();
        Lease::factory()->for($unit)->for($tenant)->create();

        $this->actingAs($landlord->owner)->get(route('properties.show', $unit->property_id))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('units.0.occupied', true)
                ->where('units.0.tenant_name', $tenant->name));

        $this->actingAs($landlord->owner)->get(route('tenants.show', $tenant))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('leases', 1)
                ->where('leases.0.unit_label', $unit->label)
                ->where('leases.0.status', 'active')
                ->where('leases.0.status_label', 'Active')
                ->where('leases.0.rent.amount', 120000000));
    }
}
