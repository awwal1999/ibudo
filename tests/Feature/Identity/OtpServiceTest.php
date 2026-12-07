<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Enums\OtpPurpose;
use App\Modules\Identity\Models\PhoneOtp;
use App\Modules\Identity\Otp\OtpService;
use App\Modules\Identity\Otp\OtpThrottledException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class OtpServiceTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '+2348031234567';

    private function service(): OtpService
    {
        return $this->app->make(OtpService::class);
    }

    public function test_code_is_sent_by_sms_and_verifies_once(): void
    {
        $this->service()->send(self::PHONE, OtpPurpose::Verify);

        $code = $this->sms->lastCodeFor(self::PHONE);
        $this->assertNotNull($code);

        $this->assertTrue($this->service()->verify(self::PHONE, OtpPurpose::Verify, $code));
        $this->assertFalse($this->service()->verify(self::PHONE, OtpPurpose::Verify, $code));
    }

    public function test_code_for_other_purpose_does_not_verify(): void
    {
        $this->service()->send(self::PHONE, OtpPurpose::Verify);
        $code = (string) $this->sms->lastCodeFor(self::PHONE);

        $this->assertFalse($this->service()->verify(self::PHONE, OtpPurpose::PasswordReset, $code));
    }

    public function test_locks_after_five_wrong_attempts(): void
    {
        $this->service()->send(self::PHONE, OtpPurpose::Verify);
        $code = (string) $this->sms->lastCodeFor(self::PHONE);
        $wrong = $code === '000000' ? '111111' : '000000';

        for ($i = 0; $i < 5; $i++) {
            $this->assertFalse($this->service()->verify(self::PHONE, OtpPurpose::Verify, $wrong));
        }

        $this->assertFalse($this->service()->verify(self::PHONE, OtpPurpose::Verify, $code));
    }

    public function test_expired_code_fails(): void
    {
        $this->service()->send(self::PHONE, OtpPurpose::Verify);
        $code = (string) $this->sms->lastCodeFor(self::PHONE);

        $this->travel(11)->minutes();

        $this->assertFalse($this->service()->verify(self::PHONE, OtpPurpose::Verify, $code));
    }

    public function test_resend_is_throttled_and_new_code_replaces_old(): void
    {
        $this->service()->send(self::PHONE, OtpPurpose::Verify);
        $old = (string) $this->sms->lastCodeFor(self::PHONE);

        try {
            $this->service()->send(self::PHONE, OtpPurpose::Verify);
            $this->fail('Expected throttle.');
        } catch (OtpThrottledException $e) {
            $this->assertGreaterThan(0, $e->retryAfterSeconds);
        }

        $this->travel(61)->seconds();
        $this->service()->send(self::PHONE, OtpPurpose::Verify);
        $new = (string) $this->sms->lastCodeFor(self::PHONE);

        if ($old !== $new) {
            $this->assertFalse($this->service()->verify(self::PHONE, OtpPurpose::Verify, $old));
        }
        $this->assertTrue($this->service()->verify(self::PHONE, OtpPurpose::Verify, $new));
    }

    public function test_raw_code_is_not_stored(): void
    {
        $this->service()->send(self::PHONE, OtpPurpose::Verify);
        $code = (string) $this->sms->lastCodeFor(self::PHONE);

        $this->assertDatabaseMissing('phone_otps', ['code_hash' => $code]);

        $row = PhoneOtp::query()->where('phone', self::PHONE)->firstOrFail();
        $this->assertTrue(Hash::check($code, $row->code_hash));
        $this->assertNotSame($code, $row->code_hash);
    }

    public function test_attempts_never_exceed_max(): void
    {
        $this->service()->send(self::PHONE, OtpPurpose::Verify);
        $code = (string) $this->sms->lastCodeFor(self::PHONE);
        $wrong = $code === '000000' ? '111111' : '000000';

        for ($i = 0; $i < 7; $i++) {
            $this->assertFalse($this->service()->verify(self::PHONE, OtpPurpose::Verify, $wrong));
        }

        $row = PhoneOtp::query()->where('phone', self::PHONE)->firstOrFail();
        $this->assertSame(5, (int) $row->attempts);
    }

    public function test_correct_code_on_fifth_attempt_succeeds(): void
    {
        $this->service()->send(self::PHONE, OtpPurpose::Verify);
        $code = (string) $this->sms->lastCodeFor(self::PHONE);
        $wrong = $code === '000000' ? '111111' : '000000';

        for ($i = 0; $i < 4; $i++) {
            $this->assertFalse($this->service()->verify(self::PHONE, OtpPurpose::Verify, $wrong));
        }

        $this->assertTrue($this->service()->verify(self::PHONE, OtpPurpose::Verify, $code));
    }

    public function test_throttle_reports_remaining_seconds(): void
    {
        $this->service()->send(self::PHONE, OtpPurpose::Verify);

        $this->travel(20)->seconds();

        try {
            $this->service()->send(self::PHONE, OtpPurpose::Verify);
            $this->fail('Expected throttle.');
        } catch (OtpThrottledException $e) {
            $this->assertGreaterThanOrEqual(1, $e->retryAfterSeconds);
            $this->assertLessThanOrEqual(40, $e->retryAfterSeconds);
        }
    }

    public function test_sixth_send_within_an_hour_is_throttled_then_recovers(): void
    {
        for ($i = 0; $i < OtpService::MAX_SENDS_PER_HOUR; $i++) {
            $this->service()->send(self::PHONE, OtpPurpose::Verify);
            $this->travel(61)->seconds();
        }

        try {
            $this->service()->send(self::PHONE, OtpPurpose::Verify);
            $this->fail('Expected hourly throttle.');
        } catch (OtpThrottledException $e) {
            $this->assertGreaterThan(60, $e->retryAfterSeconds);
        }

        $this->travel(61)->minutes();

        $this->service()->send(self::PHONE, OtpPurpose::Verify);
        $this->assertNotNull($this->sms->lastCodeFor(self::PHONE));
    }

    public function test_eleventh_send_within_a_day_is_throttled(): void
    {
        for ($i = 0; $i < OtpService::MAX_SENDS_PER_DAY; $i++) {
            $this->service()->send(self::PHONE, OtpPurpose::Verify);
            $this->travel(13)->minutes();
        }

        $this->expectException(OtpThrottledException::class);
        $this->service()->send(self::PHONE, OtpPurpose::Verify);
    }

    public function test_per_phone_failed_guess_lock_rejects_correct_code(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->service()->send(self::PHONE, OtpPurpose::Verify);
            $code = (string) $this->sms->lastCodeFor(self::PHONE);
            $wrong = $code === '000000' ? '111111' : '000000';
            for ($j = 0; $j < 5; $j++) {
                $this->assertFalse($this->service()->verify(self::PHONE, OtpPurpose::Verify, $wrong));
            }
            $this->travel(61)->seconds();
        }

        $this->service()->send(self::PHONE, OtpPurpose::Verify);
        $fresh = (string) $this->sms->lastCodeFor(self::PHONE);

        $this->assertFalse($this->service()->verify(self::PHONE, OtpPurpose::Verify, $fresh));
    }
}
