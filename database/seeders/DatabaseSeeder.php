<?php

namespace Database\Seeders;

use App\Models\User;
use App\Modules\Identity\Enums\Role;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call(RolesSeeder::class);

        // User::factory(10)->create();

        $user = User::factory()->create([
            'name' => 'Test Landlord',
            'phone' => '+2348000000001',
            'active_role' => Role::Landlord->value,
        ]);

        $user->assignRole(Role::Landlord->value);
    }
}
