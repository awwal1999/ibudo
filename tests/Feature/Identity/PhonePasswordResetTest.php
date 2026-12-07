<?php

namespace Tests\Feature\Identity;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PhonePasswordResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_forgot_password_screen_renders(): void
    {
        $this->get(route('password.request'))->assertOk();
    }

    public function test_code_is_sent_to_existing_user(): void
    {
        User::factory()->create(['phone' => '+2348031234567']);

        $this->post(route('password.email'), ['phone' => '08031234567'])
            ->assertRedirect(route('password.reset', ['phone' => '+2348031234567']));

        $this->assertNotNull($this->sms->lastCodeFor('+2348031234567'));
    }

    public function test_unknown_phone_gets_same_response_without_sms(): void
    {
        $this->post(route('password.email'), ['phone' => '08031234567'])
            ->assertRedirect(route('password.reset', ['phone' => '+2348031234567']));

        $this->assertSame([], $this->sms->sent);
    }

    public function test_password_can_be_reset_with_valid_code(): void
    {
        $user = User::factory()->unverifiedPhone()->create(['phone' => '+2348031234567']);
        $this->post(route('password.email'), ['phone' => '08031234567']);
        $code = (string) $this->sms->lastCodeFor($user->phone);

        $this->post(route('password.update'), [
            'phone' => '+2348031234567',
            'code' => $code,
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertRedirect(route('login'));

        $user->refresh();
        $this->assertTrue(Hash::check('new-password-123', $user->password));
        $this->assertTrue($user->hasVerifiedPhone());
    }

    public function test_invalid_code_is_rejected(): void
    {
        $user = User::factory()->create(['phone' => '+2348031234567']);
        $this->post(route('password.email'), ['phone' => '08031234567']);
        $code = (string) $this->sms->lastCodeFor($user->phone);

        $this->post(route('password.update'), [
            'phone' => '+2348031234567',
            'code' => $code === '000000' ? '111111' : '000000',
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertSessionHasErrors('code');

        $this->assertTrue(Hash::check('password', $user->fresh()->password));
    }

    public function test_array_phone_input_yields_validation_error(): void
    {
        $this->post(route('password.email'), ['phone' => ['x']])
            ->assertSessionHasErrors('phone');
    }
}
