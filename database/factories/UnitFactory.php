<?php

namespace Database\Factories;

use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Unit>
 */
class UnitFactory extends Factory
{
    protected $model = Unit::class;

    public function definition(): array
    {
        return [
            'property_id' => Property::factory(),
            'landlord_id' => fn (array $attributes) => Property::query()->where('id', $attributes['property_id'])->firstOrFail()->landlord_id,
            'label' => 'Flat '.fake()->unique()->numberBetween(1, 9999),
        ];
    }
}
