<?php

namespace Tests\Feature\Identity;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SeedingTest extends TestCase
{
    use RefreshDatabase;

    public function test_roles_exist_after_migrations(): void
    {
        $this->assertTrue(Role::where('name', 'landlord')->exists());
    }

    public function test_database_seeder_creates_loginable_landlord(): void
    {
        $this->seed(DatabaseSeeder::class);

        $user = User::where('phone', '+2348000000001')->firstOrFail();
        $this->assertTrue($user->hasVerifiedPhone());
        $this->assertTrue($user->hasRole('landlord'));
        $this->assertSame('landlord', $user->active_role);
        $this->assertTrue(Hash::check('password', $user->password));
    }
}
