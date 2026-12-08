<?php

namespace Database\Factories;

use App\Models\User;
use App\Modules\Identity\Enums\Role;
use App\Modules\Portfolio\Models\Landlord;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Landlord>
 */
class LandlordFactory extends Factory
{
    protected $model = Landlord::class;

    public function definition(): array
    {
        return [
            'owner_user_id' => User::factory(),
            'display_name' => fake()->name(),
            'country' => 'NG',
            'currency' => 'NGN',
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (Landlord $landlord) {
            $owner = $landlord->owner;

            if (! $owner->hasRole(Role::Landlord->value)) {
                $owner->assignRole(Role::Landlord->value);
            }

            $owner->switchRole(Role::Landlord);
        });
    }
}
