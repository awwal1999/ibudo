<?php

namespace Tests\Unit\Identity;

use App\Modules\Identity\Otp\OtpThrottledException;
use PHPUnit\Framework\TestCase;

class OtpThrottledExceptionTest extends TestCase
{
    public function test_human_retry_after(): void
    {
        $this->assertSame('30 seconds', (new OtpThrottledException(30))->humanRetryAfter());
        $this->assertSame('1 second', (new OtpThrottledException(1))->humanRetryAfter());
        $this->assertSame('1 minute', (new OtpThrottledException(60))->humanRetryAfter());
        $this->assertSame('3 minutes', (new OtpThrottledException(150))->humanRetryAfter());
        $this->assertSame('1 hour', (new OtpThrottledException(3600))->humanRetryAfter());
        $this->assertSame('24 hours', (new OtpThrottledException(86400))->humanRetryAfter());
    }
}
