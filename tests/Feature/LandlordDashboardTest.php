<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\CreatesLandlords;
use Tests\TestCase;

class LandlordDashboardTest extends TestCase
{
    use CreatesLandlords, RefreshDatabase;

    public function test_landlord_sees_portfolio_overview(): void
    {
        $this->travelTo(Carbon::parse('2027-11-15 10:00:00', 'Africa/Lagos'));
        $landlord = $this->createLandlord();
        $property = Property::factory()->for($landlord)->create(['name' => 'Palm Court']);
        $occupied = Unit::factory()->for($property)->create(['label' => 'Flat 1']);
        Unit::factory()->for($property)->create();
        $tenant = Tenant::factory()->for($landlord)->create(['name' => 'Chinedu']);
        Tenant::factory()->for($landlord)->create(['user_id' => User::factory()]);
        Lease::factory()->for($occupied)->for($tenant)->create(['starts_on' => '2027-01-01', 'ends_on' => '2027-12-31']);
        $other = $this->createLandlord();
        $otherUnit = Unit::factory()->for(Property::factory()->for($other))->create();
        Unit::factory()->for(Property::factory()->for($other))->count(2)->create();
        Tenant::factory()->for($other)->create();
        $otherTenant = Tenant::factory()->for($other)->create(['user_id' => null]);
        Lease::factory()->for($otherUnit)->for($otherTenant)->create(['starts_on' => '2027-01-01', 'ends_on' => '2027-12-01']);

        $this->actingAs($landlord->owner)->get(route('dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('landlord/dashboard')
                ->where('overview.properties', 1)
                ->where('overview.units', 2)
                ->where('overview.occupied_units', 1)
                ->where('overview.vacant_units', 1)
                ->where('overview.tenants', 2)
                ->where('overview.offline_tenants', 1)
                ->where('overview.active_leases', 1)
                ->has('overview.ending_soon', 1)
                ->where('overview.ending_soon.0.tenant_name', 'Chinedu')
                ->where('overview.ending_soon.0.unit_label', 'Flat 1')
                ->where('overview.ending_soon.0.ends_on', '2027-12-31')
                ->where('landlord.id', $landlord->id));
    }

    public function test_user_without_landlord_role_sees_generic_dashboard(): void
    {
        $this->actingAs(User::factory()->create())->get(route('dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page->component('dashboard'));
    }
}
