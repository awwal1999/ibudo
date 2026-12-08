<?php

namespace Tests\Feature\Portfolio;

use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\ManagerScope;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesLandlords;
use Tests\Concerns\CreatesManagers;
use Tests\TestCase;

class ManagerAccessTest extends TestCase
{
    use CreatesLandlords, CreatesManagers, RefreshDatabase;

    public function test_owner_scope_grants_every_permission_on_all_properties(): void
    {
        $landlord = $this->createLandlord();
        app(CurrentLandlord::class)->set($landlord);

        $scope = app(LandlordAccess::class)->forUserOrFail($landlord->owner);

        $this->assertTrue($scope->owner);
        $this->assertSame($landlord->id, $scope->landlordId);
        $this->assertTrue($scope->coversAllProperties());
        $this->assertTrue($scope->canCreateProperties());
        foreach (LandlordPermission::cases() as $permission) {
            $this->assertTrue($scope->grants($permission));
        }
    }

    public function test_selected_manager_scope_reflects_the_assignment(): void
    {
        $landlord = $this->createLandlord();
        $a = Property::factory()->for($landlord)->create();
        $b = Property::factory()->for($landlord)->create();
        $assignment = $this->createManager(
            $landlord,
            ManagerScope::Selected,
            [LandlordPermission::TenantsView, LandlordPermission::PropertiesManage],
            [$a],
        );
        app(CurrentLandlord::class)->set($landlord);
        $access = app(LandlordAccess::class);

        $scope = $access->forUserOrFail($assignment->manager);

        $this->assertFalse($scope->owner);
        $this->assertSame([$a->id], $scope->propertyIds);
        $this->assertTrue($scope->covers($a->id));
        $this->assertFalse($scope->covers($b->id));
        $this->assertTrue($scope->grants(LandlordPermission::TenantsView));
        $this->assertFalse($scope->grants(LandlordPermission::LeasesManage));
        $this->assertFalse($scope->canCreateProperties());
        $this->assertTrue($scope->canManageProperty($landlord->id, $a->id));
        $this->assertFalse($scope->canManageProperty($landlord->id, $b->id));
        $this->assertSame(['tenants.view', 'properties.manage'], $scope->permissionValues());
        $this->assertTrue($access->allows($assignment->manager, $landlord->id, LandlordPermission::TenantsView, $a->id));
        $this->assertFalse($access->allows($assignment->manager, $landlord->id, LandlordPermission::TenantsView, $b->id));
        $this->assertFalse($access->isOwner($assignment->manager, $landlord->id));
    }

    public function test_all_scope_manager_with_properties_manage_can_create_properties(): void
    {
        $landlord = $this->createLandlord();
        $assignment = $this->createManager($landlord, ManagerScope::All, [LandlordPermission::PropertiesManage]);
        app(CurrentLandlord::class)->set($landlord);

        $scope = app(LandlordAccess::class)->forUserOrFail($assignment->manager);

        $this->assertTrue($scope->coversAllProperties());
        $this->assertTrue($scope->canCreateProperties());
        $this->assertFalse($scope->grants(LandlordPermission::TenantsView));
    }

    public function test_revoked_and_foreign_assignments_grant_nothing(): void
    {
        $landlord = $this->createLandlord();
        $other = $this->createLandlord();
        $revoked = $this->createManager($landlord);
        $revoked->forceFill(['revoked_at' => now()])->save();
        $foreign = $this->createManager($other);
        app(CurrentLandlord::class)->set($landlord);
        $access = app(LandlordAccess::class);

        $this->assertNull($access->forUser($revoked->manager));
        $this->assertNull($access->forUser($foreign->manager));
        $this->assertFalse($access->allows($foreign->manager, $landlord->id, LandlordPermission::TenantsView));

        $this->expectException(AuthorizationException::class);
        $access->forUserOrFail($foreign->manager);
    }

    public function test_scope_is_cached_until_flushed(): void
    {
        $landlord = $this->createLandlord();
        $assignment = $this->createManager($landlord);
        app(CurrentLandlord::class)->set($landlord);
        $access = app(LandlordAccess::class);

        $this->assertNotNull($access->forUser($assignment->manager));
        $assignment->forceFill(['revoked_at' => now()])->save();
        $this->assertNotNull($access->forUser($assignment->manager));

        $access->flush();
        $this->assertNull($access->forUser($assignment->manager));
    }

    public function test_only_one_active_assignment_per_manager_and_landlord(): void
    {
        $landlord = $this->createLandlord();
        $assignment = $this->createManager($landlord);

        $assignment->forceFill(['revoked_at' => now()])->save();
        $this->createManager($landlord, user: $assignment->manager);

        $this->expectException(QueryException::class);
        $this->createManager($landlord, user: $assignment->manager);
    }

    public function test_visibility_scopes_for_selected_manager(): void
    {
        $landlord = $this->createLandlord();
        $a = Property::factory()->for($landlord)->create();
        $b = Property::factory()->for($landlord)->create();
        $unitA = Unit::factory()->for($a)->create();
        $unitB = Unit::factory()->for($b)->create();
        $manager = $this->createManager($landlord, ManagerScope::Selected, [LandlordPermission::TenantsView], [$a])->manager;

        $pastInA = Tenant::factory()->for($landlord)->create();
        $leaseA = Lease::factory()->for($unitA)->for($pastInA)->create([
            'starts_on' => '2025-01-01', 'ends_on' => '2025-12-31', 'status' => LeaseStatus::Ended,
        ]);
        $inB = Tenant::factory()->for($landlord)->create();
        Lease::factory()->for($unitB)->for($inB)->create();
        $mineWithoutLease = Tenant::factory()->for($landlord)->create(['created_by_user_id' => $manager->id]);
        Tenant::factory()->for($landlord)->create();
        $mineLeasedInB = Tenant::factory()->for($landlord)->create(['created_by_user_id' => $manager->id]);
        Lease::factory()->for($unitB)->for($mineLeasedInB)->create([
            'starts_on' => '2028-01-01', 'ends_on' => '2028-12-31', 'status' => LeaseStatus::Upcoming,
        ]);
        Property::factory()->create();

        app(CurrentLandlord::class)->set($landlord);
        $scope = app(LandlordAccess::class)->forUserOrFail($manager);

        $this->assertSame([$a->id], Property::query()->visibleTo($scope)->pluck('id')->all());
        $this->assertSame([$unitA->id], Unit::query()->visibleTo($scope)->pluck('id')->all());
        $this->assertSame([$leaseA->id], Lease::query()->visibleTo($scope)->pluck('id')->all());
        $this->assertEqualsCanonicalizing(
            [$pastInA->id, $mineWithoutLease->id],
            Tenant::query()->visibleTo($scope)->pluck('id')->all(),
        );
        $this->assertTrue($pastInA->isVisibleTo($scope));
        $this->assertFalse($inB->isVisibleTo($scope));
        $this->assertFalse($mineLeasedInB->isVisibleTo($scope));
    }

    public function test_all_scope_manager_sees_the_whole_landlord_and_nothing_else(): void
    {
        $landlord = $this->createLandlord();
        Property::factory()->for($landlord)->count(2)->create();
        Tenant::factory()->for($landlord)->count(3)->create();
        Property::factory()->create();
        Tenant::factory()->create();
        $manager = $this->createManager($landlord)->manager;

        app(CurrentLandlord::class)->set($landlord);
        $scope = app(LandlordAccess::class)->forUserOrFail($manager);

        $this->assertSame(2, Property::query()->visibleTo($scope)->count());
        $this->assertSame(3, Tenant::query()->visibleTo($scope)->count());
    }

    public function test_allows_without_a_property_is_landlord_level_for_a_selected_manager(): void
    {
        $landlord = $this->createLandlord();
        $a = Property::factory()->for($landlord)->create();
        $b = Property::factory()->for($landlord)->create();
        $manager = $this->createManager($landlord, ManagerScope::Selected, [LandlordPermission::TenantsView], [$a])->manager;
        app(CurrentLandlord::class)->set($landlord);
        $access = app(LandlordAccess::class);

        // Pin current semantics: a null property checks the permission only, not property coverage.
        $this->assertTrue($access->allows($manager, $landlord->id, LandlordPermission::TenantsView));
        $this->assertTrue($access->allows($manager, $landlord->id, LandlordPermission::TenantsView, $a->id));
        $this->assertFalse($access->allows($manager, $landlord->id, LandlordPermission::TenantsView, $b->id));
        $this->assertFalse($access->allows($manager, $landlord->id, LandlordPermission::LeasesManage));
    }

    public function test_selected_scope_with_zero_properties_sees_nothing(): void
    {
        $landlord = $this->createLandlord();
        $unit = Unit::factory()->for(Property::factory()->for($landlord))->create();
        Lease::factory()->for($unit)->create();
        Tenant::factory()->for($landlord)->create();
        $manager = $this->createManager($landlord, ManagerScope::Selected, [LandlordPermission::TenantsView])->manager;
        app(CurrentLandlord::class)->set($landlord);

        $scope = app(LandlordAccess::class)->forUserOrFail($manager);

        $this->assertSame([], $scope->propertyIds);
        $this->assertSame(0, Property::query()->visibleTo($scope)->count());
        $this->assertSame(0, Unit::query()->visibleTo($scope)->count());
        $this->assertSame(0, Lease::query()->visibleTo($scope)->count());
        $this->assertSame(0, Tenant::query()->visibleTo($scope)->count());
    }

    public function test_own_unleased_tenant_is_visible_to_a_selected_manager(): void
    {
        $landlord = $this->createLandlord();
        $a = Property::factory()->for($landlord)->create();
        $manager = $this->createManager($landlord, ManagerScope::Selected, [LandlordPermission::TenantsView], [$a])->manager;
        $mine = Tenant::factory()->for($landlord)->create(['created_by_user_id' => $manager->id]);
        $notMine = Tenant::factory()->for($landlord)->create();
        app(CurrentLandlord::class)->set($landlord);

        $scope = app(LandlordAccess::class)->forUserOrFail($manager);

        $this->assertTrue($mine->isVisibleTo($scope));
        $this->assertFalse($notMine->isVisibleTo($scope));
    }

    public function test_lease_visibility_for_an_all_scope_manager_is_the_whole_landlord(): void
    {
        $landlord = $this->createLandlord();
        $leases = Lease::factory()->count(2)->sequence(
            fn () => ['unit_id' => Unit::factory()->for(Property::factory()->for($landlord))],
        )->create();
        Lease::factory()->create();
        $manager = $this->createManager($landlord)->manager;
        app(CurrentLandlord::class)->set($landlord);

        $scope = app(LandlordAccess::class)->forUserOrFail($manager);

        $this->assertEqualsCanonicalizing($leases->modelKeys(), Lease::query()->visibleTo($scope)->pluck('id')->all());
    }
}
