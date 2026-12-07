<?php

namespace Tests\Feature\Identity;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PhoneVerificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_sends_verification_code(): void
    {
        $this->post(route('register.store'), [
            'name' => 'Ada Obi',
            'phone' => '08031234567',
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $this->assertNotNull($this->sms->lastCodeFor('+2348031234567'));
    }

    public function test_unverified_user_is_redirected_to_notice(): void
    {
        $user = User::factory()->unverifiedPhone()->create();

        $this->actingAs($user)->get(route('dashboard'))
            ->assertRedirect(route('phone.verification.notice'));
    }

    public function test_correct_code_verifies_phone(): void
    {
        $user = User::factory()->unverifiedPhone()->create();

        $this->actingAs($user)->post(route('phone.verification.send'))->assertSessionHasNoErrors();
        $code = (string) $this->sms->lastCodeFor($user->phone);

        $this->actingAs($user)->post(route('phone.verification.verify'), ['code' => $code])
            ->assertRedirect(route('dashboard', absolute: false));

        $this->assertTrue($user->fresh()->hasVerifiedPhone());
    }

    public function test_wrong_code_is_rejected(): void
    {
        $user = User::factory()->unverifiedPhone()->create();
        $this->actingAs($user)->post(route('phone.verification.send'));
        $code = (string) $this->sms->lastCodeFor($user->phone);

        $this->actingAs($user)
            ->post(route('phone.verification.verify'), ['code' => $code === '000000' ? '111111' : '000000'])
            ->assertSessionHasErrors('code');

        $this->assertFalse($user->fresh()->hasVerifiedPhone());
    }

    public function test_resend_is_throttled(): void
    {
        $user = User::factory()->unverifiedPhone()->create();

        $this->actingAs($user)->post(route('phone.verification.send'))->assertSessionHasNoErrors();
        $this->actingAs($user)->post(route('phone.verification.send'))->assertSessionHasErrors('code');
    }

    public function test_verified_user_skips_notice(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('phone.verification.notice'))
            ->assertRedirect(route('dashboard', absolute: false));
    }

    public function test_verified_user_send_redirects_to_dashboard_without_sms(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('phone.verification.send'))
            ->assertRedirect(route('dashboard', absolute: false));

        $this->assertSame([], $this->sms->sent);
    }
}
