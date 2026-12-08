<?php

namespace App\Modules\Portfolio;

use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Access\LandlordContext;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Portfolio\Policies\PropertyPolicy;
use App\Modules\Portfolio\Policies\UnitPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class PortfolioServiceProvider extends ServiceProvider
{
    /** @var list<string> */
    public const LANDLORD_MIDDLEWARE = ['web', 'auth', 'phone.verified', 'active.role:landlord,manager', 'landlord.context'];

    /** @var list<string> */
    public const MANAGER_CHOOSER_MIDDLEWARE = ['web', 'auth', 'phone.verified', 'active.role:manager'];

    public function register(): void
    {
        $this->app->scoped(CurrentLandlord::class);
        $this->app->scoped(LandlordAccess::class);
        $this->app->scoped(LandlordContext::class);
    }

    public function boot(): void
    {
        Gate::policy(Property::class, PropertyPolicy::class);
        Gate::policy(Unit::class, UnitPolicy::class);

        Route::middleware(self::LANDLORD_MIDDLEWARE)->group(__DIR__.'/routes.php');
        Route::middleware(self::MANAGER_CHOOSER_MIDDLEWARE)->group(__DIR__.'/routes-context.php');
    }
}
