<?php

namespace Tests\Feature\Portfolio;

use App\Models\User;
use App\Modules\Identity\Enums\Role;
use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Access\LandlordContext;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\ManagerScope;
use App\Modules\Portfolio\Models\Landlord;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Portfolio\PortfolioServiceProvider;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\CreatesLandlords;
use Tests\Concerns\CreatesManagers;
use Tests\TestCase;

class ManagerContextTest extends TestCase
{
    use CreatesLandlords, CreatesManagers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware(PortfolioServiceProvider::LANDLORD_MIDDLEWARE)
            ->get('/_test/context', fn () => response()->json(['id' => app(CurrentLandlord::class)->id()]));
    }

    public function test_landlord_routes_accept_owners_and_managers(): void
    {
        $this->assertContains('active.role:landlord,manager', PortfolioServiceProvider::LANDLORD_MIDDLEWARE);
    }

    public function test_manager_with_one_assignment_is_auto_selected_without_creating_a_landlord(): void
    {
        $landlord = $this->createLandlord();
        $manager = $this->createManager($landlord)->manager;

        $this->actingAs($manager)->getJson('/_test/context')->assertOk()->assertJson(['id' => $landlord->id]);

        $this->assertSame($landlord->id, session(LandlordContext::SESSION_KEY));
        $this->assertSame(1, Landlord::count());
    }

    public function test_manager_with_several_assignments_must_choose(): void
    {
        $first = $this->createLandlord();
        $second = $this->createLandlord();
        $manager = $this->createManager($first)->manager;
        $this->createManager($second, user: $manager);

        $this->actingAs($manager)->get('/_test/context')->assertRedirect(route('landlord-context.edit'));
        $this->actingAs($manager)->get(route('landlord-context.edit'))
            ->assertInertia(fn (AssertableInertia $page) => $page->component('landlord/choose')->has('landlords', 2));

        $this->actingAs($manager)->put(route('landlord-context.update'), ['landlord_id' => $second->id])
            ->assertRedirect(route('dashboard'));
        $this->actingAs($manager)->getJson('/_test/context')->assertJson(['id' => $second->id]);
    }

    public function test_manager_cannot_choose_a_landlord_without_an_active_assignment(): void
    {
        $mine = $this->createLandlord();
        $other = $this->createLandlord();
        $manager = $this->createManager($mine)->manager;

        $this->actingAs($manager)->put(route('landlord-context.update'), ['landlord_id' => $other->id])->assertForbidden();
        $this->actingAs($manager)->put(route('landlord-context.update'), [])->assertForbidden();
    }

    public function test_choice_is_rechecked_every_request_and_revocation_is_immediate(): void
    {
        $first = $this->createLandlord();
        $second = $this->createLandlord();
        $firstAssignment = $this->createManager($first);
        $manager = $firstAssignment->manager;
        $secondAssignment = $this->createManager($second, user: $manager);

        $this->actingAs($manager)->withSession([LandlordContext::SESSION_KEY => $first->id])
            ->getJson('/_test/context')->assertJson(['id' => $first->id]);

        $firstAssignment->forceFill(['revoked_at' => now()])->save();
        $this->actingAs($manager)->getJson('/_test/context')->assertJson(['id' => $second->id]);

        $secondAssignment->forceFill(['revoked_at' => now()])->save();
        $this->actingAs($manager)->get('/_test/context')->assertRedirect(route('landlord-context.edit'));
        $this->assertNull(session(LandlordContext::SESSION_KEY));
    }

    public function test_manager_without_assignments_never_creates_a_landlord(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::Manager->value);
        $user->switchRole(Role::Manager);

        $this->actingAs($user)->get('/_test/context')->assertRedirect(route('landlord-context.edit'));
        $this->actingAs($user)->get(route('dashboard'))->assertRedirect(route('landlord-context.edit'));
        $this->actingAs($user)->get(route('landlord-context.edit'))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('landlords', 0));

        $this->assertDatabaseCount('landlords', 0);
    }

    public function test_owners_cannot_use_the_manager_chooser(): void
    {
        $landlord = $this->createLandlord();

        $this->actingAs($landlord->owner)->get(route('landlord-context.edit'))->assertForbidden();
        $this->actingAs($landlord->owner)->put(route('landlord-context.update'), ['landlord_id' => $landlord->id])->assertForbidden();
    }

    public function test_shared_landlord_prop_for_manager_lists_accessible_landlords(): void
    {
        $first = $this->createLandlord();
        $second = $this->createLandlord();
        $manager = $this->createManager($first, ManagerScope::All, [LandlordPermission::TenantsView])->manager;
        $this->createManager($second, user: $manager);

        $this->actingAs($manager)->withSession([LandlordContext::SESSION_KEY => $first->id])
            ->get(route('dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('landlord/dashboard')
                ->where('landlord.id', $first->id)
                ->where('landlord.role', 'manager')
                ->where('landlord.permissions', ['tenants.view'])
                ->has('landlord.accessible', 2));
    }

    public function test_owner_shared_prop_has_owner_role_and_all_permissions(): void
    {
        $landlord = $this->createLandlord();

        $this->actingAs($landlord->owner)->get(route('dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('landlord.role', 'owner')
                ->has('landlord.permissions', count(LandlordPermission::cases()))
                ->has('landlord.accessible', 1)
                ->where('landlord.accessible.0.id', $landlord->id));
    }

    public function test_shared_landlord_prop_is_only_sent_on_landlord_context_routes(): void
    {
        $landlord = $this->createLandlord();

        $this->actingAs($landlord->owner)->get(route('dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('landlord.id', $landlord->id));

        // CurrentLandlord stays resolved between requests inside one test (and under Octane); the prop must not leak.
        $this->actingAs($landlord->owner)->get(route('profile.edit'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('landlord', null));
    }

    public function test_nav_prop_is_shared_off_landlord_context_routes_without_resolving_the_landlord(): void
    {
        $landlord = $this->createLandlord();
        $manager = $this->createManager($landlord, ManagerScope::All, [LandlordPermission::TenantsView])->manager;

        $this->actingAs($manager)->get(route('profile.edit'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('landlord', null)
                ->where('nav.id', $landlord->id)
                ->where('nav.role', 'manager')
                ->where('nav.permissions', ['tenants.view'])
                ->has('nav.accessible', 1));

        $this->assertFalse(app(CurrentLandlord::class)->isResolved());
    }

    public function test_nav_prop_follows_the_session_choice_for_a_manager_of_several_landlords(): void
    {
        $first = $this->createLandlord();
        $second = $this->createLandlord();
        $manager = $this->createManager($first)->manager;
        $this->createManager($second, ManagerScope::All, [LandlordPermission::TenantsView], user: $manager);

        $this->actingAs($manager)->withSession([LandlordContext::SESSION_KEY => $second->id])->get(route('profile.edit'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('nav.id', $second->id)
                ->where('nav.permissions', ['tenants.view'])
                ->has('nav.accessible', 2));
    }

    public function test_nav_prop_is_null_for_a_manager_who_must_choose(): void
    {
        $first = $this->createLandlord();
        $second = $this->createLandlord();
        $manager = $this->createManager($first)->manager;
        $this->createManager($second, user: $manager);

        $this->actingAs($manager)->get(route('profile.edit'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('nav', null));
        $this->assertNull(session(LandlordContext::SESSION_KEY));
    }

    public function test_nav_prop_is_null_for_an_owner_without_a_landlord_row_and_none_is_created(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::Landlord->value);
        $user->switchRole(Role::Landlord);

        $this->actingAs($user)->get(route('profile.edit'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('nav', null));

        $this->assertDatabaseCount('landlords', 0);
    }

    public function test_nav_prop_for_an_owner_has_owner_role(): void
    {
        $landlord = $this->createLandlord();

        $this->actingAs($landlord->owner)->get(route('profile.edit'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('landlord', null)
                ->where('nav.id', $landlord->id)
                ->where('nav.role', 'owner')
                ->has('nav.permissions', count(LandlordPermission::cases())));
    }

    public function test_nav_prop_is_null_for_tenants_and_roleless_users(): void
    {
        $tenant = User::factory()->create();
        $tenant->assignRole(Role::Tenant->value);
        $tenant->switchRole(Role::Tenant);
        $roleless = User::factory()->create();

        $this->actingAs($tenant)->get(route('profile.edit'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('nav', null));
        $this->actingAs($roleless)->get(route('profile.edit'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('nav', null));
    }

    public function test_manager_dashboard_is_limited_to_visible_records(): void
    {
        $this->travelTo(Carbon::parse('2027-11-15 10:00:00', 'Africa/Lagos'));
        $landlord = $this->createLandlord();
        $a = Property::factory()->for($landlord)->create();
        $b = Property::factory()->for($landlord)->create();
        $unitA = Unit::factory()->for($a)->create();
        Unit::factory()->for($b)->count(2)->create();
        $tenant = Tenant::factory()->for($landlord)->create(['name' => 'Chinedu']);
        Lease::factory()->for($unitA)->for($tenant)->create(['starts_on' => '2027-01-01', 'ends_on' => '2027-12-31']);
        Tenant::factory()->for($landlord)->create();
        $manager = $this->createManager($landlord, ManagerScope::Selected, [LandlordPermission::TenantsView], [$a])->manager;

        $this->actingAs($manager)->get(route('dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('landlord/dashboard')
                ->where('overview.properties', 1)
                ->where('overview.units', 1)
                ->where('overview.occupied_units', 1)
                ->where('overview.vacant_units', 0)
                ->where('overview.tenants', 1)
                ->where('overview.active_leases', 1)
                ->where('overview.can_view_tenants', true)
                ->has('overview.ending_soon', 1)
                ->where('overview.ending_soon.0.tenant_name', 'Chinedu'));
    }

    public function test_manager_without_tenants_view_gets_no_tenant_figures(): void
    {
        $this->travelTo(Carbon::parse('2027-11-15 10:00:00', 'Africa/Lagos'));
        $landlord = $this->createLandlord();
        $unit = Unit::factory()->for(Property::factory()->for($landlord))->create();
        Lease::factory()->for($unit)->create(['starts_on' => '2027-01-01', 'ends_on' => '2027-12-31']);
        $manager = $this->createManager($landlord)->manager;

        $this->actingAs($manager)->get(route('dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('overview.units', 1)
                ->where('overview.can_view_tenants', false)
                ->where('overview.tenants', 0)
                ->has('overview.ending_soon', 0));
    }

    public function test_tampered_session_landlord_with_several_assignments_sends_the_manager_to_the_chooser(): void
    {
        $first = $this->createLandlord();
        $second = $this->createLandlord();
        $foreign = $this->createLandlord();
        $manager = $this->createManager($first)->manager;
        $this->createManager($second, user: $manager);

        $this->actingAs($manager)->withSession([LandlordContext::SESSION_KEY => $foreign->id])
            ->get('/_test/context')->assertRedirect(route('landlord-context.edit'));

        $this->assertNull(session(LandlordContext::SESSION_KEY));
    }

    public function test_dual_role_user_context_follows_the_active_role(): void
    {
        $own = $this->createLandlord();
        $managed = $this->createLandlord();
        $user = $own->owner;
        $this->createManager($managed, user: $user);

        $this->actingAs($user)->getJson('/_test/context')->assertJson(['id' => $managed->id]);

        $user->switchRole(Role::Landlord);
        $this->actingAs($user)->getJson('/_test/context')->assertJson(['id' => $own->id]);
        $this->assertSame(2, Landlord::count());
    }
}
