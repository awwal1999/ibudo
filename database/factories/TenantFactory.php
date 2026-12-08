<?php

namespace Database\Factories;

use App\Modules\Portfolio\Models\Landlord;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Tenant>
 */
class TenantFactory extends Factory
{
    protected $model = Tenant::class;

    public function definition(): array
    {
        return [
            'landlord_id' => Landlord::factory(),
            'user_id' => null,
            'name' => fake()->name(),
            'phone' => '+234805'.fake()->unique()->numerify('#######'),
            'email' => null,
        ];
    }
}
