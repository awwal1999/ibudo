<?php

namespace Tests\Feature\Tenancy;

use App\Models\User;
use App\Modules\Admin\Models\AuditLog;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\ManagerScope;
use App\Modules\Portfolio\Models\Landlord;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\CreatesLandlords;
use Tests\Concerns\CreatesManagers;
use Tests\TestCase;

class ManagerTenancyAccessTest extends TestCase
{
    use CreatesLandlords, CreatesManagers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-15 10:00:00', 'Africa/Lagos'));
    }

    /**
     * @return array{Landlord, Unit, Unit}
     */
    private function portfolio(): array
    {
        $landlord = $this->createLandlord();

        return [
            $landlord,
            Unit::factory()->for(Property::factory()->for($landlord))->create(['label' => 'A1']),
            Unit::factory()->for(Property::factory()->for($landlord))->create(['label' => 'B1']),
        ];
    }

    /**
     * Manager scoped to the property of $unit.
     *
     * @param  list<LandlordPermission>  $permissions
     */
    private function selectedManager(Landlord $landlord, Unit $unit, array $permissions): User
    {
        return $this->createManager($landlord, ManagerScope::Selected, $permissions, [$unit->property])->manager;
    }

    public function test_selected_manager_sees_only_tenants_leased_in_scope_or_created_by_them(): void
    {
        [$landlord, $unitA, $unitB] = $this->portfolio();
        $manager = $this->selectedManager($landlord, $unitA, [LandlordPermission::TenantsView]);
        $inA = Tenant::factory()->for($landlord)->create(['name' => 'Ada']);
        Lease::factory()->for($unitA)->for($inA)->create();
        $inB = Tenant::factory()->for($landlord)->create(['name' => 'Bola']);
        Lease::factory()->for($unitB)->for($inB)->create();
        $mine = Tenant::factory()->for($landlord)->create(['name' => 'Chidi', 'created_by_user_id' => $manager->id]);

        $this->actingAs($manager)->get(route('tenants.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('tenants', 2)
                ->where('tenants.0.name', 'Ada')
                ->where('tenants.1.name', 'Chidi')
                ->where('can.create', false));
        $this->actingAs($manager)->get(route('tenants.show', $inA))->assertOk();
        $this->actingAs($manager)->get(route('tenants.show', $mine))->assertOk();
        $this->actingAs($manager)->get(route('tenants.show', $inB))->assertForbidden();
    }

    public function test_selected_manager_cannot_edit_or_update_tenants_outside_scope(): void
    {
        [$landlord, $unitA, $unitB] = $this->portfolio();
        $manager = $this->selectedManager($landlord, $unitA, [LandlordPermission::TenantsView, LandlordPermission::TenantsEdit]);
        $inB = Tenant::factory()->for($landlord)->create(['name' => 'Bola']);
        Lease::factory()->for($unitB)->for($inB)->create();
        $otherManagers = Tenant::factory()->for($landlord)->create(['name' => 'Efe', 'created_by_user_id' => $landlord->owner_user_id]);

        foreach ([$inB, $otherManagers] as $tenant) {
            $this->actingAs($manager)->get(route('tenants.show', $tenant))->assertForbidden();
            $this->actingAs($manager)->get(route('tenants.edit', $tenant))->assertForbidden();
            $this->actingAs($manager)->put(route('tenants.update', $tenant), ['name' => 'Hijacked', 'phone' => $tenant->phone])
                ->assertForbidden();
        }

        $this->assertSame('Bola', $inB->fresh()?->name);
        $this->assertSame('Efe', $otherManagers->fresh()?->name);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_tenants_view_is_required_to_list_tenants(): void
    {
        [$landlord, $unitA] = $this->portfolio();
        $manager = $this->selectedManager($landlord, $unitA, []);

        $this->actingAs($manager)->get(route('tenants.index'))->assertForbidden();
    }

    public function test_manager_with_tenants_create_records_the_creator_and_is_audited(): void
    {
        [$landlord, $unitA] = $this->portfolio();
        $manager = $this->selectedManager($landlord, $unitA, [LandlordPermission::TenantsView, LandlordPermission::TenantsCreate]);

        $this->actingAs($manager)->post(route('tenants.store'), ['name' => 'Dayo', 'phone' => '0803 555 0000'])
            ->assertRedirect();

        $tenant = Tenant::query()->where('name', 'Dayo')->firstOrFail();
        $this->assertSame($manager->id, $tenant->created_by_user_id);
        $this->assertSame($landlord->id, $tenant->landlord_id);
        $this->actingAs($manager)->get(route('tenants.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('tenants', 1)->where('can.create', true));

        $log = AuditLog::query()->where('action', 'tenant.created')->firstOrFail();
        $this->assertSame($manager->id, $log->actor_user_id);
        $this->assertSame($landlord->id, $log->landlord_id);
        $this->assertSame($tenant->id, $log->subject_id);
        $this->assertSame('+2348035550000', $log->after['phone'] ?? null);
    }

    public function test_writes_need_their_permission_and_delete_is_owner_only(): void
    {
        [$landlord, $unitA] = $this->portfolio();
        $viewer = $this->selectedManager($landlord, $unitA, [LandlordPermission::TenantsView]);
        $tenant = Tenant::factory()->for($landlord)->create(['created_by_user_id' => $viewer->id]);

        $this->actingAs($viewer)->post(route('tenants.store'), ['name' => '', 'phone' => 'bad'])->assertForbidden();
        $this->actingAs($viewer)->put(route('tenants.update', $tenant), ['name' => '', 'phone' => 'bad'])->assertForbidden();
        $this->actingAs($viewer)->get(route('tenants.show', $tenant))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.update', false)->where('can.create_lease', false));

        $editor = $this->createManager($landlord, ManagerScope::All, LandlordPermission::assignable())->manager;
        $this->actingAs($editor)->put(route('tenants.update', $tenant), ['name' => 'Renamed', 'phone' => $tenant->phone])
            ->assertRedirect(route('tenants.show', $tenant));
        $this->actingAs($editor)->get(route('tenants.edit', $tenant))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.delete', false));
        $this->actingAs($editor)->delete(route('tenants.destroy', $tenant))->assertForbidden();

        $this->assertModelExists($tenant);
        $this->assertSame(1, AuditLog::query()->where('action', 'tenant.updated')->count());
    }

    public function test_lease_manager_is_limited_to_units_and_tenants_in_scope(): void
    {
        [$landlord, $unitA, $unitB] = $this->portfolio();
        $manager = $this->selectedManager($landlord, $unitA, [LandlordPermission::TenantsView, LandlordPermission::LeasesManage]);
        $pastInA = Tenant::factory()->for($landlord)->create();
        Lease::factory()->for($unitA)->for($pastInA)->create([
            'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'status' => LeaseStatus::Ended,
        ]);
        $outside = Tenant::factory()->for($landlord)->create();
        $mine = Tenant::factory()->for($landlord)->create(['created_by_user_id' => $manager->id]);
        $payload = fn (Unit $unit, Tenant $tenant) => [
            'unit_id' => $unit->id, 'tenant_id' => $tenant->id, 'starts_on' => '2027-02-01',
            'ends_on' => '2028-01-31', 'period' => 'annual', 'rent' => '1,000,000',
        ];

        $this->actingAs($manager)->get(route('leases.create'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('units', 1)
                ->where('units.0.id', $unitA->id)
                ->has('tenants', 2));
        $this->actingAs($manager)->post(route('leases.store'), $payload($unitB, $mine))->assertNotFound();
        $this->actingAs($manager)->post(route('leases.store'), $payload($unitA, $outside))->assertNotFound();
        $this->actingAs($manager)->post(route('leases.store'), $payload($unitA, $mine))
            ->assertRedirect(route('tenants.show', $mine));

        $log = AuditLog::query()->where('action', 'lease.created')->firstOrFail();
        $this->assertSame($manager->id, $log->actor_user_id);
        $this->assertSame($landlord->id, $log->landlord_id);
        $this->assertSame($unitA->id, $log->after['unit_id'] ?? null);
    }

    public function test_lease_creation_also_needs_tenants_view(): void
    {
        [$landlord, $unitA] = $this->portfolio();
        $manager = $this->selectedManager($landlord, $unitA, [LandlordPermission::LeasesManage]);

        $this->actingAs($manager)->get(route('leases.create'))->assertForbidden();
        $this->actingAs($manager)->post(route('leases.store'), ['unit_id' => 'x'])->assertForbidden();
    }

    public function test_manager_can_end_leases_only_in_scope(): void
    {
        [$landlord, $unitA, $unitB] = $this->portfolio();
        $leaseA = Lease::factory()->for($unitA)->create();
        $leaseB = Lease::factory()->for($unitB)->create();
        $manager = $this->selectedManager($landlord, $unitA, [LandlordPermission::TenantsView, LandlordPermission::LeasesManage]);

        $this->actingAs($manager)->post(route('leases.end', $leaseB))->assertForbidden();
        $this->actingAs($manager)->post(route('leases.end', $leaseA), ['terminated_on' => '2027-01-14'])->assertRedirect();

        $this->assertSame(LeaseStatus::Ended, $leaseA->fresh()?->status);
        $this->assertSame(LeaseStatus::Active, $leaseB->fresh()?->status);
        $log = AuditLog::query()->where('action', 'lease.ended')->firstOrFail();
        $this->assertSame(['status' => 'active'], $log->before);
        $this->assertSame(['status' => 'ended', 'terminated_on' => '2027-01-14'], $log->after);
    }

    public function test_lease_and_tenant_writes_also_need_tenants_view(): void
    {
        [$landlord, $unitA] = $this->portfolio();
        $lease = Lease::factory()->for($unitA)->create();
        $leaseOnly = $this->createManager($landlord, ManagerScope::All, [LandlordPermission::LeasesManage])->manager;
        $editOnly = $this->createManager($landlord, ManagerScope::All, [LandlordPermission::TenantsEdit])->manager;

        $this->actingAs($leaseOnly)->post(route('leases.end', $lease))->assertForbidden();
        $this->actingAs($editOnly)->put(route('tenants.update', $lease->tenant), ['name' => '', 'phone' => 'bad'])->assertForbidden();
        $this->actingAs($editOnly)->get(route('tenants.edit', $lease->tenant))->assertForbidden();

        $this->assertSame(LeaseStatus::Active, $lease->fresh()?->status);
    }

    public function test_tenant_page_lists_only_leases_in_scope_with_manage_flags(): void
    {
        [$landlord, $unitA, $unitB] = $this->portfolio();
        $tenant = Tenant::factory()->for($landlord)->create();
        Lease::factory()->for($unitA)->for($tenant)->create([
            'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'status' => LeaseStatus::Ended,
        ]);
        Lease::factory()->for($unitB)->for($tenant)->create();
        $manager = $this->selectedManager($landlord, $unitA, [LandlordPermission::TenantsView, LandlordPermission::LeasesManage]);

        $this->actingAs($manager)->get(route('tenants.show', $tenant))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('leases', 1)
                ->where('leases.0.unit_label', 'A1')
                ->where('leases.0.status_label', 'Ended')
                ->where('leases.0.can_end', false)
                ->where('leases.0.can_manage', true)
                ->where('can.create_lease', true));

        $this->actingAs($landlord->owner)->get(route('tenants.show', $tenant))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('leases', 2)
                ->where('leases.0.can_manage', true)
                ->where('leases.1.can_manage', true)
                ->where('can.update', true));
    }

    public function test_owner_tenant_pages_expose_all_actions(): void
    {
        [$landlord] = $this->portfolio();
        $tenant = Tenant::factory()->for($landlord)->create();

        $this->actingAs($landlord->owner)->get(route('tenants.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.create', true));
        $this->actingAs($landlord->owner)->get(route('tenants.edit', $tenant))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.delete', true));
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_all_scope_manager_sees_every_tenant_of_the_landlord_and_can_lease_any_unit(): void
    {
        [$landlord, $unitA, $unitB] = $this->portfolio();
        $leased = Tenant::factory()->for($landlord)->create();
        Lease::factory()->for($unitA)->for($leased)->create();
        $unleased = Tenant::factory()->for($landlord)->create();
        $foreign = Tenant::factory()->create();
        $manager = $this->createManager($landlord, ManagerScope::All, [LandlordPermission::TenantsView, LandlordPermission::LeasesManage])->manager;

        $this->actingAs($manager)->get(route('tenants.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('tenants', 2));
        $this->actingAs($manager)->get(route('tenants.show', $foreign))->assertForbidden();

        $this->actingAs($manager)->post(route('leases.store'), [
            'unit_id' => $unitB->id, 'tenant_id' => $unleased->id, 'starts_on' => '2027-02-01',
            'ends_on' => '2028-01-31', 'period' => 'annual', 'rent' => '1,000,000',
        ])->assertRedirect(route('tenants.show', $unleased));

        $this->assertSame(1, Lease::query()->where('tenant_id', $unleased->id)->where('unit_id', $unitB->id)->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'lease.created')->where('actor_user_id', $manager->id)->count());
    }

    public function test_manager_created_tenant_disappears_once_leased_only_outside_scope(): void
    {
        [$landlord, $unitA, $unitB] = $this->portfolio();
        $manager = $this->selectedManager($landlord, $unitA, [LandlordPermission::TenantsView]);
        $tenant = Tenant::factory()->for($landlord)->create(['created_by_user_id' => $manager->id]);

        $this->actingAs($manager)->get(route('tenants.show', $tenant))->assertOk();

        Lease::factory()->for($unitB)->for($tenant)->create();

        $this->actingAs($manager)->get(route('tenants.show', $tenant))->assertForbidden();
        $this->actingAs($manager)->get(route('tenants.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('tenants', 0));
    }
}
