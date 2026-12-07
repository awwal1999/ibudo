<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_screen_can_be_rendered(): void
    {
        $this->get(route('register'))->assertOk();
    }

    public function test_new_users_can_register_with_local_phone_number(): void
    {
        $response = $this->post(route('register.store'), [
            'name' => 'Ada Obi',
            'phone' => '0803 123 4567',
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard', absolute: false));

        $user = User::firstOrFail();
        $this->assertSame('+2348031234567', $user->phone);
        $this->assertNull($user->email);
        $this->assertNull($user->phone_verified_at);
    }

    public function test_email_is_optional_but_must_be_unique(): void
    {
        User::factory()->create(['email' => 'taken@example.com']);

        $this->post(route('register.store'), [
            'name' => 'Ada Obi',
            'phone' => '08031234567',
            'email' => 'taken@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertSessionHasErrors('email');
    }

    public function test_phone_must_be_valid_and_unique(): void
    {
        User::factory()->create(['phone' => '+2348031234567']);

        $this->post(route('register.store'), [
            'name' => 'A', 'phone' => '08031234567',
            'password' => 'password', 'password_confirmation' => 'password',
        ])->assertSessionHasErrors('phone');

        $this->post(route('register.store'), [
            'name' => 'B', 'phone' => '12345',
            'password' => 'password', 'password_confirmation' => 'password',
        ])->assertSessionHasErrors('phone');

        $this->assertGuest();
    }
}
