<?php

namespace Database\Factories;

use App\Modules\Portfolio\Enums\PropertyType;
use App\Modules\Portfolio\Models\Landlord;
use App\Modules\Portfolio\Models\Property;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Property>
 */
class PropertyFactory extends Factory
{
    protected $model = Property::class;

    public function definition(): array
    {
        return [
            'landlord_id' => Landlord::factory(),
            'name' => fake()->streetName().' Court',
            'address' => fake()->streetAddress().', Lagos',
            'type' => PropertyType::ApartmentBuilding,
        ];
    }
}
