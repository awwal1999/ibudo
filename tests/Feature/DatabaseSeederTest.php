<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Identity\Enums\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DatabaseSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeder_is_idempotent_and_creates_verified_landlord(): void
    {
        $this->seed();
        $this->seed();

        $users = User::where('phone', '+2348000000001')->get();
        $this->assertCount(1, $users);
        $this->assertTrue($users[0]->hasVerifiedPhone());
        $this->assertSame(Role::Landlord, $users[0]->activeRole());
    }

    public function test_roles_exist_from_migrations_without_seeding(): void
    {
        $this->assertSame(
            collect(Role::cases())->map->value->sort()->values()->all(),
            \Spatie\Permission\Models\Role::pluck('name')->sort()->values()->all(),
        );
    }
}
