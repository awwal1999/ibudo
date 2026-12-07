<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Contracts\SmsProvider;
use App\Modules\Identity\Sms\LogSmsProvider;
use RuntimeException;
use Tests\TestCase;

class SmsProviderBindingTest extends TestCase
{
    public function test_log_driver_is_rejected_in_production(): void
    {
        $this->app['env'] = 'production';
        config(['services.sms.driver' => 'log']);
        $this->app->forgetInstance(SmsProvider::class);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('SMS_DRIVER=log is not allowed in production.');

        $this->app->make(SmsProvider::class);
    }

    public function test_log_driver_resolves_outside_production(): void
    {
        $this->app['env'] = 'local';
        config(['services.sms.driver' => 'log']);
        $this->app->forgetInstance(SmsProvider::class);

        $this->assertInstanceOf(LogSmsProvider::class, $this->app->make(SmsProvider::class));
    }
}
