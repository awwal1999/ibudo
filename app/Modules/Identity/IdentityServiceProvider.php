<?php

namespace App\Modules\Identity;

use App\Modules\Identity\Contracts\SmsProvider;
use App\Modules\Identity\Invites\InviteHandlers;
use App\Modules\Identity\Listeners\SendPhoneVerificationCode;
use App\Modules\Identity\Sms\LogSmsProvider;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use RuntimeException;

class IdentityServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(SmsProvider::class, function () {
            $driver = config('services.sms.driver');

            if ($driver === 'log' && $this->app->isProduction()) {
                throw new RuntimeException('SMS_DRIVER=log is not allowed in production.');
            }

            return match ($driver) {
                'log' => new LogSmsProvider,
                default => throw new InvalidArgumentException('Unknown SMS driver ['.config('services.sms.driver').'].'),
            };
        });

        $this->app->singleton(InviteHandlers::class);
    }

    public function boot(): void
    {
        Event::listen(Registered::class, SendPhoneVerificationCode::class);

        Route::middleware('web')->group(__DIR__.'/routes.php');
    }
}
