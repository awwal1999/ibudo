<?php

namespace Tests\Feature\Portfolio;

use App\Modules\Admin\Models\AuditLog;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\ManagerScope;
use App\Modules\Portfolio\Models\Landlord;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Models\Lease;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\CreatesLandlords;
use Tests\Concerns\CreatesManagers;
use Tests\TestCase;

class ManagerPortfolioAccessTest extends TestCase
{
    use CreatesLandlords, CreatesManagers, RefreshDatabase;

    /**
     * @return array{Landlord, Property, Property}
     */
    private function landlordWithTwoProperties(): array
    {
        $landlord = $this->createLandlord();

        return [
            $landlord,
            Property::factory()->for($landlord)->create(['name' => 'A Court']),
            Property::factory()->for($landlord)->create(['name' => 'B Court']),
        ];
    }

    public function test_view_only_manager_sees_selected_properties_without_edit_rights(): void
    {
        [$landlord, $a, $b] = $this->landlordWithTwoProperties();
        $unit = Unit::factory()->for($a)->create(['label' => 'Flat 1']);
        Lease::factory()->for($unit)->create();
        $manager = $this->createManager($landlord, ManagerScope::Selected, [], [$a])->manager;

        $this->actingAs($manager)->get(route('properties.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('properties', 1)
                ->where('properties.0.id', $a->id)
                ->where('can.create', false));
        $this->actingAs($manager)->get(route('properties.show', $a))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('units', 1)
                ->where('units.0.occupied', true)
                ->where('units.0.tenant_name', null)
                ->where('can.update', false)
                ->where('can.manage_units', false)
                ->where('can.create_lease', false));
        $this->actingAs($manager)->get(route('properties.show', $b))->assertForbidden();
        $this->actingAs($manager)->get(route('properties.edit', $a))->assertForbidden();
        $this->actingAs($manager)->get(route('properties.create'))->assertForbidden();
        $this->actingAs($manager)->post(route('properties.store'), ['name' => '', 'type' => 'bogus'])->assertForbidden();
        $this->actingAs($manager)->post(route('properties.units.store', $a), ['label' => 'Flat 9'])->assertForbidden();

        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_selected_manager_with_properties_manage_edits_selected_properties_and_units(): void
    {
        [$landlord, $a, $b] = $this->landlordWithTwoProperties();
        $unit = Unit::factory()->for($a)->create(['label' => 'Flat 1']);
        $manager = $this->createManager($landlord, ManagerScope::Selected, [LandlordPermission::PropertiesManage], [$a])->manager;

        $this->actingAs($manager)->get(route('properties.show', $a))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.update', true)->where('can.manage_units', true));
        $this->actingAs($manager)->get(route('properties.edit', $a))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.delete', false));
        $this->actingAs($manager)->get(route('units.edit', $unit))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.delete', false));

        $this->actingAs($manager)->put(route('properties.update', $a), [
            'name' => 'A Renamed', 'address' => $a->address, 'type' => 'house',
        ])->assertRedirect(route('properties.show', $a));
        $this->actingAs($manager)->post(route('properties.units.store', $a), ['label' => 'Flat 2'])
            ->assertRedirect(route('properties.show', $a));
        $this->actingAs($manager)->put(route('units.update', $unit), ['label' => 'Flat 1A'])
            ->assertRedirect(route('properties.show', $a));

        $this->actingAs($manager)->put(route('properties.update', $b), ['name' => 'x', 'address' => 'y', 'type' => 'house'])->assertForbidden();
        $this->actingAs($manager)->post(route('properties.store'), ['name' => 'New', 'address' => 'Somewhere', 'type' => 'house'])->assertForbidden();
        $this->actingAs($manager)->delete(route('properties.destroy', $a))->assertForbidden();
        $this->actingAs($manager)->delete(route('units.destroy', $unit))->assertForbidden();

        $log = AuditLog::query()->where('action', 'property.updated')->firstOrFail();
        $this->assertSame($manager->id, $log->actor_user_id);
        $this->assertSame($landlord->id, $log->landlord_id);
        $this->assertSame($a->id, $log->subject_id);
        $this->assertSame('A Court', $log->before['name'] ?? null);
        $this->assertSame('A Renamed', $log->after['name'] ?? null);
        $this->assertSame(1, AuditLog::query()->where('action', 'unit.created')->where('landlord_id', $landlord->id)->count());
        $unitLog = AuditLog::query()->where('action', 'unit.updated')->firstOrFail();
        $this->assertSame(['label' => 'Flat 1'], $unitLog->before);
        $this->assertSame(['label' => 'Flat 1A'], $unitLog->after);
    }

    public function test_all_scope_manager_with_properties_manage_can_create_properties(): void
    {
        $landlord = $this->createLandlord();
        $manager = $this->createManager($landlord, ManagerScope::All, [LandlordPermission::PropertiesManage])->manager;

        $this->actingAs($manager)->get(route('properties.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.create', true));
        $this->actingAs($manager)->post(route('properties.store'), [
            'name' => 'Palm Court', 'address' => '12 Admiralty Way', 'type' => 'house',
        ])->assertRedirect();

        $property = Property::query()->where('name', 'Palm Court')->firstOrFail();
        $this->assertSame($landlord->id, $property->landlord_id);
        $log = AuditLog::query()->where('action', 'property.created')->firstOrFail();
        $this->assertSame($manager->id, $log->actor_user_id);
        $this->assertSame($landlord->id, $log->landlord_id);
        $this->assertDatabaseCount('landlords', 1);
    }

    public function test_owner_sees_every_action_and_owner_writes_are_not_audited(): void
    {
        $landlord = $this->createLandlord();
        $property = Property::factory()->for($landlord)->create();
        $unit = Unit::factory()->for($property)->create();
        $owner = $landlord->owner;

        $this->actingAs($owner)->get(route('properties.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.create', true));
        $this->actingAs($owner)->get(route('properties.show', $property))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('can.update', true)
                ->where('can.manage_units', true)
                ->where('can.create_lease', true));
        $this->actingAs($owner)->get(route('properties.edit', $property))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.delete', true));
        $this->actingAs($owner)->get(route('units.edit', $unit))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.delete', true));
        $this->actingAs($owner)->put(route('properties.update', $property), [
            'name' => 'Renamed', 'address' => 'Address', 'type' => 'house',
        ])->assertRedirect();

        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_manager_of_another_landlord_cannot_reach_this_landlords_property(): void
    {
        [, $a] = $this->landlordWithTwoProperties();
        $other = $this->createLandlord();
        $manager = $this->createManager($other, ManagerScope::All, [LandlordPermission::PropertiesManage])->manager;

        $this->actingAs($manager)->get(route('properties.show', $a))->assertForbidden();
        $this->actingAs($manager)->put(route('properties.update', $a), ['name' => '', 'type' => 'bogus'])->assertForbidden();
        $this->actingAs($manager)->get(route('properties.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('properties', 0));
    }
}
