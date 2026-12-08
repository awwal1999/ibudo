<?php

namespace App\Modules\Portfolio;

use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Access\LandlordAccess;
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
    public const LANDLORD_MIDDLEWARE = ['web', 'auth', 'phone.verified', 'active.role:landlord', 'landlord.context'];

    public function register(): void
    {
        $this->app->scoped(CurrentLandlord::class);
        $this->app->scoped(LandlordAccess::class);
    }

    public function boot(): void
    {
        Gate::policy(Property::class, PropertyPolicy::class);
        Gate::policy(Unit::class, UnitPolicy::class);

        Route::middleware(self::LANDLORD_MIDDLEWARE)->group(__DIR__.'/routes.php');
    }
}
