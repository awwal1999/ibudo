<?php

namespace Database\Seeders;

use App\Models\User;
use App\Modules\Identity\Enums\Role;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(RolesSeeder::class);

        $user = User::firstOrCreate(
            ['phone' => '+2348000000001'],
            ['name' => 'Test Landlord', 'email' => 'test@example.com', 'password' => 'password'],
        );

        if (! $user->hasVerifiedPhone()) {
            $user->markPhoneAsVerified();
        }

        if (! $user->hasRole(Role::Landlord->value)) {
            $user->assignRole(Role::Landlord->value);
        }

        $user->switchRole(Role::Landlord);
    }
}
