<?php

namespace App\Modules\Identity\Otp;

use App\Modules\Identity\Contracts\SmsProvider;
use App\Modules\Identity\Enums\OtpPurpose;
use App\Modules\Identity\Models\PhoneOtp;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

final class OtpService
{
    public const TTL_MINUTES = 10;

    public const MAX_ATTEMPTS = 5;

    public const RESEND_SECONDS = 60;

    public function __construct(private readonly SmsProvider $sms) {}

    public function send(string $phone, OtpPurpose $purpose): void
    {
        $key = "otp-send:{$purpose->value}:{$phone}";

        if (RateLimiter::tooManyAttempts($key, 1)) {
            throw new OtpThrottledException(RateLimiter::availableIn($key));
        }

        RateLimiter::hit($key, self::RESEND_SECONDS);

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        PhoneOtp::query()
            ->where('phone', $phone)
            ->where('purpose', $purpose->value)
            ->whereNull('consumed_at')
            ->update(['consumed_at' => now()]);

        PhoneOtp::create([
            'phone' => $phone,
            'purpose' => $purpose,
            'code_hash' => Hash::make($code),
            'attempts' => 0,
            'expires_at' => now()->addMinutes(self::TTL_MINUTES),
        ]);

        $this->sms->send($phone, "Your verification code is {$code}. It expires in ".self::TTL_MINUTES.' minutes.');
    }

    public function verify(string $phone, OtpPurpose $purpose, string $code): bool
    {
        $otp = PhoneOtp::query()
            ->where('phone', $phone)
            ->where('purpose', $purpose->value)
            ->whereNull('consumed_at')
            ->where('expires_at', '>', now())
            ->latest('id')
            ->first();

        if ($otp === null || $otp->attempts >= self::MAX_ATTEMPTS) {
            return false;
        }

        $otp->increment('attempts');

        if (! Hash::check($code, $otp->code_hash)) {
            return false;
        }

        $otp->update(['consumed_at' => now()]);

        return true;
    }
}
