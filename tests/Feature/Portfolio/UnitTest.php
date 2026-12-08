<?php

namespace Tests\Feature\Portfolio;

use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesLandlords;
use Tests\TestCase;

class UnitTest extends TestCase
{
    use CreatesLandlords, RefreshDatabase;

    public function test_landlord_can_add_unit_to_property(): void
    {
        $landlord = $this->createLandlord();
        $property = Property::factory()->for($landlord)->create();

        $this->actingAs($landlord->owner)->post(route('properties.units.store', $property), ['label' => 'Flat 2B'])
            ->assertRedirect(route('properties.show', $property));

        $unit = Unit::firstOrFail();
        $this->assertSame('Flat 2B', $unit->label);
        $this->assertSame($landlord->id, $unit->landlord_id);
        $this->assertSame($property->id, $unit->property_id);
    }

    public function test_unit_label_unique_within_property_only(): void
    {
        $landlord = $this->createLandlord();
        $property = Property::factory()->for($landlord)->create();
        $other = Property::factory()->for($landlord)->create();
        Unit::factory()->for($property)->create(['label' => 'Flat 1']);

        $this->actingAs($landlord->owner)->post(route('properties.units.store', $property), ['label' => 'Flat 1'])
            ->assertSessionHasErrors('label');
        $this->actingAs($landlord->owner)->post(route('properties.units.store', $other), ['label' => 'Flat 1'])
            ->assertSessionHasNoErrors();
    }

    public function test_landlord_can_rename_and_delete_unit(): void
    {
        $landlord = $this->createLandlord();
        $unit = Unit::factory()->for(Property::factory()->for($landlord))->create(['label' => 'A']);

        $this->actingAs($landlord->owner)->get(route('units.edit', $unit))->assertOk();
        $this->actingAs($landlord->owner)->put(route('units.update', $unit), ['label' => 'B'])
            ->assertRedirect(route('properties.show', $unit->property_id));
        $this->assertSame('B', $unit->fresh()->label);

        $this->actingAs($landlord->owner)->delete(route('units.destroy', $unit))
            ->assertRedirect(route('properties.show', $unit->property_id));
        $this->assertModelMissing($unit);
    }

    public function test_other_landlords_units_are_forbidden(): void
    {
        $landlord = $this->createLandlord();
        $foreignProperty = Property::factory()->create();
        $foreignUnit = Unit::factory()->for($foreignProperty)->create();
        $owner = $landlord->owner;

        $this->actingAs($owner)->post(route('properties.units.store', $foreignProperty), ['label' => 'X'])->assertForbidden();
        $this->actingAs($owner)->get(route('units.edit', $foreignUnit))->assertForbidden();
        $this->actingAs($owner)->put(route('units.update', $foreignUnit), ['label' => 'X'])->assertForbidden();
        $this->actingAs($owner)->delete(route('units.destroy', $foreignUnit))->assertForbidden();
    }

    public function test_foreign_duplicate_label_is_forbidden_not_validation_error(): void
    {
        $landlord = $this->createLandlord();
        $foreignProperty = Property::factory()->create();
        $foreignUnit = Unit::factory()->for($foreignProperty)->create(['label' => 'Flat 1']);
        Unit::factory()->for($foreignProperty)->create(['label' => 'Flat 2']);

        $this->actingAs($landlord->owner)
            ->post(route('properties.units.store', $foreignProperty), ['label' => 'Flat 1'])
            ->assertForbidden()
            ->assertSessionHasNoErrors();

        $this->actingAs($landlord->owner)
            ->put(route('units.update', $foreignUnit), ['label' => 'Flat 2'])
            ->assertForbidden()
            ->assertSessionHasNoErrors();
    }

    public function test_unit_label_uniqueness_ignores_case(): void
    {
        $landlord = $this->createLandlord();
        $property = Property::factory()->for($landlord)->create();
        $unit = Unit::factory()->for($property)->create(['label' => 'Flat 1']);
        Unit::factory()->for($property)->create(['label' => 'Flat 2']);

        $this->actingAs($landlord->owner)->post(route('properties.units.store', $property), ['label' => 'FLAT 1'])
            ->assertSessionHasErrors(['label' => 'This property already has a unit with that label.']);
        $this->actingAs($landlord->owner)->put(route('units.update', $unit), ['label' => 'flat 2'])
            ->assertSessionHasErrors('label');
        $this->actingAs($landlord->owner)->put(route('units.update', $unit), ['label' => 'FLAT 1'])
            ->assertSessionHasNoErrors();
        $this->assertSame('FLAT 1', $unit->fresh()?->label);
    }

    public function test_database_rejects_case_insensitive_duplicate_labels(): void
    {
        $unit = Unit::factory()->create(['label' => 'Flat 1']);

        $this->expectException(QueryException::class);

        Unit::factory()->for($unit->property)->create(['label' => 'flat 1']);
    }
}
