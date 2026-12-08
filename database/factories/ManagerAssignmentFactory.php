<?php

namespace Database\Factories;

use App\Models\User;
use App\Modules\Portfolio\Enums\ManagerScope;
use App\Modules\Portfolio\Models\Landlord;
use App\Modules\Portfolio\Models\ManagerAssignment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ManagerAssignment>
 */
class ManagerAssignmentFactory extends Factory
{
    protected $model = ManagerAssignment::class;

    public function definition(): array
    {
        return [
            'manager_user_id' => User::factory(),
            'landlord_id' => Landlord::factory(),
            'scope' => ManagerScope::All,
            'permissions' => [],
            'revoked_at' => null,
        ];
    }
}
