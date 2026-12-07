<?php

namespace Tests\Feature\Identity;

use App\Models\User;
use App\Modules\Identity\Enums\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class RolesTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_makes_user_a_landlord_with_active_role(): void
    {
        $this->post(route('register.store'), [
            'name' => 'Ada Obi',
            'phone' => '08031234567',
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $user = User::firstOrFail();
        $this->assertTrue($user->hasRole(Role::Landlord->value));
        $this->assertSame(Role::Landlord, $user->activeRole());
    }

    public function test_active_role_falls_back_to_first_held_role(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::Tenant->value);

        $this->assertSame(Role::Tenant, $user->activeRole());
    }

    public function test_user_can_switch_to_held_role(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::Landlord->value, Role::Tenant->value);

        $this->actingAs($user)
            ->put(route('active-role.update'), ['role' => 'tenant'])
            ->assertRedirect(route('dashboard', absolute: false));

        $this->assertSame(Role::Tenant, $user->fresh()->activeRole());
    }

    public function test_user_cannot_switch_to_role_not_held(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::Tenant->value);

        $this->actingAs($user)
            ->put(route('active-role.update'), ['role' => 'super_admin'])
            ->assertForbidden();
    }

    public function test_roles_are_shared_with_frontend(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::Landlord->value);

        $this->actingAs($user)->get(route('dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('auth.roles', ['landlord'])
                ->where('auth.activeRole', 'landlord'));
    }
}
