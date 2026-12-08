<?php

namespace Tests\Feature\Portfolio;

use App\Models\User;
use App\Modules\Identity\Enums\Role;
use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\CreatesLandlords;
use Tests\TestCase;

class PropertyTest extends TestCase
{
    use CreatesLandlords, RefreshDatabase;

    public function test_index_lists_only_own_properties_with_unit_counts(): void
    {
        $landlord = $this->createLandlord();
        $mine = Property::factory()->for($landlord)->create(['name' => 'Palm Court']);
        Unit::factory()->for($mine)->count(2)->create();
        Property::factory()->create();

        $this->actingAs($landlord->owner)->get(route('properties.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('properties/index')
                ->has('properties', 1)
                ->where('properties.0.name', 'Palm Court')
                ->where('properties.0.units_count', 2)
                ->where('landlord.id', $landlord->id));
    }

    public function test_landlord_can_create_property(): void
    {
        $landlord = $this->createLandlord();

        $response = $this->actingAs($landlord->owner)->post(route('properties.store'), [
            'name' => 'Palm Court',
            'address' => '12 Admiralty Way, Lekki',
            'type' => 'apartment_building',
        ]);

        $property = Property::firstOrFail();
        $response->assertRedirect(route('properties.show', $property));
        $this->assertSame($landlord->id, $property->landlord_id);
    }

    public function test_property_validation(): void
    {
        $landlord = $this->createLandlord();

        $this->actingAs($landlord->owner)->post(route('properties.store'), [
            'name' => '', 'address' => '', 'type' => 'castle',
        ])->assertSessionHasErrors(['name', 'address', 'type']);
    }

    public function test_landlord_can_update_and_delete_empty_property(): void
    {
        $landlord = $this->createLandlord();
        $property = Property::factory()->for($landlord)->create();

        $this->actingAs($landlord->owner)->put(route('properties.update', $property), [
            'name' => 'Renamed', 'address' => 'New address', 'type' => 'house',
        ])->assertRedirect(route('properties.show', $property));
        $this->assertSame('Renamed', $property->fresh()->name);

        $this->actingAs($landlord->owner)->delete(route('properties.destroy', $property))
            ->assertRedirect(route('properties.index'));
        $this->assertModelMissing($property);
    }

    public function test_property_with_units_cannot_be_deleted(): void
    {
        $landlord = $this->createLandlord();
        $property = Property::factory()->for($landlord)->create();
        Unit::factory()->for($property)->create();

        $this->actingAs($landlord->owner)->delete(route('properties.destroy', $property))
            ->assertSessionHasErrors('property');
        $this->assertModelExists($property);
    }

    public function test_other_landlords_property_is_forbidden(): void
    {
        $landlord = $this->createLandlord();
        $foreign = Property::factory()->create();
        $owner = $landlord->owner;

        $this->actingAs($owner)->get(route('properties.show', $foreign))->assertForbidden();
        $this->actingAs($owner)->get(route('properties.edit', $foreign))->assertForbidden();
        $this->actingAs($owner)->put(route('properties.update', $foreign), [
            'name' => 'x', 'address' => 'y', 'type' => 'house',
        ])->assertForbidden();
        $this->actingAs($owner)->delete(route('properties.destroy', $foreign))->assertForbidden();
    }

    public function test_view_any_requires_owner_of_current_landlord(): void
    {
        $landlord = $this->createLandlord();
        $other = $this->createLandlord();
        app(CurrentLandlord::class)->set($landlord);

        $this->assertTrue(Gate::forUser($landlord->owner)->allows('viewAny', Property::class));
        $this->assertFalse(Gate::forUser($other->owner)->allows('viewAny', Property::class));
    }

    public function test_tenant_role_cannot_access_properties(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::Tenant->value);

        $this->actingAs($user)->get(route('properties.index'))->assertForbidden();
    }

    public function test_show_lists_units(): void
    {
        $landlord = $this->createLandlord();
        $property = Property::factory()->for($landlord)->create();
        Unit::factory()->for($property)->create(['label' => 'Flat 2B']);

        $this->actingAs($landlord->owner)->get(route('properties.show', $property))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('properties/show')
                ->where('property.id', $property->id)
                ->has('units', 1)
                ->where('units.0.label', 'Flat 2B'));
    }

    public function test_foreign_property_update_with_invalid_payload_is_forbidden(): void
    {
        $landlord = $this->createLandlord();
        $foreign = Property::factory()->create();

        $this->actingAs($landlord->owner)
            ->put(route('properties.update', $foreign), ['name' => '', 'type' => 'bogus'])
            ->assertForbidden()
            ->assertSessionHasNoErrors();
    }
}
