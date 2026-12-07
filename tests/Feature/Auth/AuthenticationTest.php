<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Fortify\Features;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_screen_can_be_rendered(): void
    {
        $this->get(route('login'))->assertOk();
    }

    public function test_users_can_log_in_with_local_phone_format(): void
    {
        User::factory()->create(['phone' => '+2348031234567']);

        $response = $this->post(route('login.store'), [
            'phone' => '08031234567',
            'password' => 'password',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard', absolute: false));
    }

    public function test_users_with_two_factor_enabled_are_redirected_to_two_factor_challenge(): void
    {
        $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

        $user = User::factory()->withTwoFactor()->create();

        $response = $this->post(route('login'), [
            'phone' => $user->phone,
            'password' => 'password',
        ]);

        $response->assertRedirect(route('two-factor.login'));
        $response->assertSessionHas('login.id', $user->id);
        $this->assertGuest();
    }

    public function test_users_can_not_authenticate_with_invalid_password(): void
    {
        $user = User::factory()->create();

        $this->post(route('login.store'), [
            'phone' => $user->phone,
            'password' => 'wrong-password',
        ]);

        $this->assertGuest();
    }

    public function test_users_can_logout(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('logout'))->assertRedirect(route('home'));

        $this->assertGuest();
    }

    public function test_users_are_rate_limited(): void
    {
        $user = User::factory()->create();

        RateLimiter::increment(md5('login'.implode('|', [$user->phone, '127.0.0.1'])), amount: 5);

        $this->post(route('login.store'), [
            'phone' => $user->phone,
            'password' => 'wrong-password',
        ])->assertTooManyRequests();
    }

    public function test_rate_limit_applies_across_phone_formats(): void
    {
        User::factory()->create(['phone' => '+2348031234567']);

        RateLimiter::increment(md5('login'.implode('|', ['+2348031234567', '127.0.0.1'])), amount: 5);

        $this->post(route('login.store'), [
            'phone' => '0803 123 4567',
            'password' => 'wrong-password',
        ])->assertTooManyRequests();
    }

    public function test_unknown_phone_cannot_login(): void
    {
        $this->post(route('login.store'), [
            'phone' => '08039999999',
            'password' => 'password',
        ]);

        $this->assertGuest();
    }

    public function test_unparseable_phone_cannot_login(): void
    {
        $this->post(route('login.store'), [
            'phone' => 'abc',
            'password' => 'password',
        ]);

        $this->assertGuest();
    }

    public function test_array_phone_does_not_error_and_cannot_login(): void
    {
        $this->post(route('login.store'), [
            'phone' => ['x'],
            'password' => 'password',
        ])->assertStatus(302);

        $this->assertGuest();
    }
}
