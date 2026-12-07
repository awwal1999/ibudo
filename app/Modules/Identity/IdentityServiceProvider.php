<?php

namespace App\Modules\Identity;

use App\Modules\Identity\Contracts\SmsProvider;
use App\Modules\Identity\Listeners\SendPhoneVerificationCode;
use App\Modules\Identity\Sms\LogSmsProvider;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

class IdentityServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(SmsProvider::class, function () {
            return match (config('services.sms.driver')) {
                'log' => new LogSmsProvider,
                default => throw new InvalidArgumentException('Unknown SMS driver ['.config('services.sms.driver').'].'),
            };
        });
    }

    public function boot(): void
    {
        Event::listen(Registered::class, SendPhoneVerificationCode::class);

        Route::middleware('web')->group(__DIR__.'/routes.php');
    }
}
