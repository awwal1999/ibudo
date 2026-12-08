<?php

namespace Tests\Feature\Identity;

use App\Models\User;
use App\Modules\Identity\Otp\OtpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia;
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
            ->assertRedirect(route('password.reset'))
            ->assertSessionHas('password_reset_phone', '+2348031234567');

        $this->assertNotNull($this->sms->lastCodeFor('+2348031234567'));
    }

    public function test_unknown_phone_gets_same_response_without_sms(): void
    {
        $this->post(route('password.email'), ['phone' => '08031234567'])
            ->assertRedirect(route('password.reset'))
            ->assertSessionHas('password_reset_phone', '+2348031234567');

        $this->assertSame([], $this->sms->sent);
    }

    public function test_password_can_be_reset_with_valid_code(): void
    {
        $user = User::factory()->unverifiedPhone()->create(['phone' => '+2348031234567']);
        $this->post(route('password.email'), ['phone' => '08031234567']);
        $code = (string) $this->sms->lastCodeFor($user->phone);

        $this->post(route('password.update'), [
            'code' => $code,
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertRedirect(route('login'));

        $user->refresh();
        $this->assertTrue(Hash::check('new-password-123', $user->password));
        $this->assertTrue($user->hasVerifiedPhone());
        $this->assertNull(session('password_reset_phone'));
    }

    public function test_reset_screen_without_session_phone_redirects_to_request(): void
    {
        $this->get(route('password.reset'))->assertRedirect(route('password.request'));
    }

    public function test_reset_screen_renders_with_session_phone(): void
    {
        $this->withSession(['password_reset_phone' => '+2348031234567'])
            ->get(route('password.reset'))
            ->assertOk();
    }

    public function test_invalid_code_is_rejected(): void
    {
        $user = User::factory()->create(['phone' => '+2348031234567']);
        $this->post(route('password.email'), ['phone' => '08031234567']);
        $code = (string) $this->sms->lastCodeFor($user->phone);

        $this->post(route('password.update'), [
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

    public function test_throttled_send_for_existing_user_is_indistinguishable(): void
    {
        User::factory()->create(['phone' => '+2348031234567']);

        $this->post(route('password.email'), ['phone' => '08031234567']);
        $firstStatus = session('status');
        $second = $this->post(route('password.email'), ['phone' => '08031234567']);

        $second->assertRedirect(route('password.reset'));
        $second->assertSessionHasNoErrors();
        $this->assertNotNull($firstStatus);
        $this->assertSame($firstStatus, session('status'));
        $this->assertCount(1, $this->sms->sent);
    }

    public function test_repeated_send_for_unknown_phone_is_identical(): void
    {
        $this->post(route('password.email'), ['phone' => '08031234567'])
            ->assertRedirect(route('password.reset'));
        $this->post(route('password.email'), ['phone' => '08031234567'])
            ->assertRedirect(route('password.reset'))
            ->assertSessionHasNoErrors();
    }

    public function test_reset_rotates_remember_token_and_invalidates_sessions(): void
    {
        $user = User::factory()->create(['phone' => '+2348031234567', 'remember_token' => 'old-token']);
        DB::table('sessions')->insert([
            'id' => 'sess-1',
            'user_id' => $user->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'test',
            'payload' => '',
            'last_activity' => time(),
        ]);
        $this->post(route('password.email'), ['phone' => '08031234567']);

        $this->post(route('password.update'), $this->resetPayload((string) $this->sms->lastCodeFor($user->phone)))
            ->assertRedirect(route('login'));

        $this->assertNotSame('old-token', $user->fresh()->remember_token);
        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());
    }

    public function test_update_without_session_phone_fails_generically(): void
    {
        $this->post(route('password.update'), $this->resetPayload('123456'))
            ->assertSessionHasErrors('code');
    }

    public function test_unknown_phone_update_fails(): void
    {
        $this->withSession(['password_reset_phone' => '+2348031234567'])
            ->post(route('password.update'), $this->resetPayload('123456'))
            ->assertSessionHasErrors('code');
    }

    public function test_code_cannot_be_replayed(): void
    {
        $user = User::factory()->create(['phone' => '+2348031234567']);
        $this->post(route('password.email'), ['phone' => '08031234567']);
        $code = (string) $this->sms->lastCodeFor($user->phone);

        $this->post(route('password.update'), $this->resetPayload($code))->assertRedirect(route('login'));

        $this->post(route('password.update'), $this->resetPayload($code, 'another-password-456'))
            ->assertSessionHasErrors('code');
        $this->assertTrue(Hash::check('new-password-123', $user->fresh()->password));
    }

    public function test_expired_code_is_rejected(): void
    {
        $user = User::factory()->create(['phone' => '+2348031234567']);
        $this->post(route('password.email'), ['phone' => '08031234567']);
        $code = (string) $this->sms->lastCodeFor($user->phone);

        $this->travel(11)->minutes();

        $this->post(route('password.update'), $this->resetPayload($code))
            ->assertSessionHasErrors('code');
        $this->assertTrue(Hash::check('password', $user->fresh()->password));
    }

    public function test_locked_out_after_max_wrong_attempts(): void
    {
        $user = User::factory()->create(['phone' => '+2348031234567']);
        $this->post(route('password.email'), ['phone' => '08031234567']);
        $code = (string) $this->sms->lastCodeFor($user->phone);
        $wrong = $code === '000000' ? '111111' : '000000';

        for ($i = 0; $i < OtpService::MAX_ATTEMPTS; $i++) {
            $this->post(route('password.update'), $this->resetPayload($wrong))->assertSessionHasErrors('code');
        }

        $this->post(route('password.update'), $this->resetPayload($code))
            ->assertSessionHasErrors('code');
        $this->assertTrue(Hash::check('password', $user->fresh()->password));
    }

    public function test_array_inputs_yield_validation_errors_on_update(): void
    {
        $this->withSession(['password_reset_phone' => '+2348031234567'])
            ->post(route('password.update'), $this->resetPayload('123456', 'new-password-123', ['x']))
            ->assertSessionHasErrors('code');
    }

    private function resetPayload(string $code, string $password = 'new-password-123', mixed $codeOverride = null): array
    {
        return [
            'code' => $codeOverride ?? $code,
            'password' => $password,
            'password_confirmation' => $password,
        ];
    }

    public function test_reset_page_shows_masked_phone(): void
    {
        $this->post(route('password.email'), ['phone' => '08031234567']);

        $this->get(route('password.reset'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('auth/reset-password')
                ->where('maskedPhone', '+234803****567'));
    }
}
