<?php

namespace App\Modules\Identity\Otp;

use RuntimeException;

final class OtpThrottledException extends RuntimeException
{
    public function __construct(public readonly int $retryAfterSeconds)
    {
        parent::__construct("OTP resend throttled. Retry in {$retryAfterSeconds} seconds.");
    }

    public function humanRetryAfter(): string
    {
        $seconds = max(1, $this->retryAfterSeconds);

        if ($seconds < 60) {
            return $seconds.' '.($seconds === 1 ? 'second' : 'seconds');
        }

        if ($seconds < 3600) {
            $minutes = (int) ceil($seconds / 60);

            return $minutes.' '.($minutes === 1 ? 'minute' : 'minutes');
        }

        $hours = (int) ceil($seconds / 3600);

        return $hours.' '.($hours === 1 ? 'hour' : 'hours');
    }
}
