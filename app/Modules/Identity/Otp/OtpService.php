<?php

namespace App\Modules\Identity\Otp;

use App\Modules\Identity\Contracts\SmsProvider;
use App\Modules\Identity\Enums\OtpPurpose;
use App\Modules\Identity\Models\PhoneOtp;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

final class OtpService
{
    public const TTL_MINUTES = 10;

    public const MAX_ATTEMPTS = 5;

    public const RESEND_SECONDS = 60;

    public const MAX_SENDS_PER_HOUR = 5;

    public const MAX_SENDS_PER_DAY = 10;

    public const MAX_FAILURES_PER_DAY = 15;

    public function __construct(private readonly SmsProvider $sms) {}

    public function send(string $phone, OtpPurpose $purpose): void
    {
        $key = "otp-send:{$purpose->value}:{$phone}";

        $expiresAt = now()->addSeconds(self::RESEND_SECONDS)->getTimestamp();

        if (! Cache::add($key, $expiresAt, self::RESEND_SECONDS)) {
            throw new OtpThrottledException(max(1, (int) Cache::get($key) - now()->getTimestamp()));
        }

        $hourKey = "otp-hour:{$purpose->value}:{$phone}";
        $dayKey = "otp-day:{$purpose->value}:{$phone}";

        if (RateLimiter::tooManyAttempts($hourKey, self::MAX_SENDS_PER_HOUR)) {
            throw new OtpThrottledException(max(1, RateLimiter::availableIn($hourKey)));
        }

        if (RateLimiter::tooManyAttempts($dayKey, self::MAX_SENDS_PER_DAY)) {
            throw new OtpThrottledException(max(1, RateLimiter::availableIn($dayKey)));
        }

        RateLimiter::hit($hourKey, 3600);
        RateLimiter::hit($dayKey, 86400);

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        DB::transaction(function () use ($phone, $purpose, $code): void {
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
        });

        $this->sms->send($phone, "Your verification code is {$code}. It expires in ".self::TTL_MINUTES.' minutes.');
    }

    public function verify(string $phone, OtpPurpose $purpose, string $code): bool
    {
        $failKey = "otp-fail:{$purpose->value}:{$phone}";

        if (RateLimiter::tooManyAttempts($failKey, self::MAX_FAILURES_PER_DAY)) {
            return false;
        }

        $otp = PhoneOtp::query()
            ->where('phone', $phone)
            ->where('purpose', $purpose->value)
            ->whereNull('consumed_at')
            ->where('expires_at', '>', now())
            ->latest('id')
            ->first();

        if ($otp === null) {
            return false;
        }

        $claimed = PhoneOtp::query()
            ->whereKey($otp->id)
            ->whereNull('consumed_at')
            ->where('attempts', '<', self::MAX_ATTEMPTS)
            ->increment('attempts');

        if ($claimed === 0) {
            return false;
        }

        if (! Hash::check($code, $otp->code_hash)) {
            RateLimiter::hit($failKey, 86400);

            return false;
        }

        $consumed = PhoneOtp::query()
            ->whereKey($otp->id)
            ->whereNull('consumed_at')
            ->update(['consumed_at' => now()]);

        return $consumed === 1;
    }
}
