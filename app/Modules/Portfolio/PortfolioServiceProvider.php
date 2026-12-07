<?php

namespace App\Modules\Portfolio;

use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Access\LandlordAccess;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class PortfolioServiceProvider extends ServiceProvider
{
    /** @var list<string> */
    public const LANDLORD_MIDDLEWARE = ['web', 'auth', 'phone.verified', 'active.role:landlord', 'landlord.context'];

    public function register(): void
    {
        $this->app->scoped(CurrentLandlord::class);
        $this->app->scoped(LandlordAccess::class);
    }

    public function boot(): void
    {
        Route::middleware(self::LANDLORD_MIDDLEWARE)->group(__DIR__.'/routes.php');
    }
}
