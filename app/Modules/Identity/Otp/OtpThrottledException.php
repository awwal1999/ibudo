<?php

namespace App\Modules\Identity\Otp;

use RuntimeException;

final class OtpThrottledException extends RuntimeException
{
    public function __construct(public readonly int $retryAfterSeconds)
    {
        parent::__construct("OTP resend throttled. Retry in {$retryAfterSeconds} seconds.");
    }
}
