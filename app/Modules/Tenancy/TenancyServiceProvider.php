<?php

namespace App\Modules\Tenancy;

use App\Modules\Portfolio\Contracts\UnitOccupancy;
use App\Modules\Portfolio\PortfolioServiceProvider;
use App\Modules\Tenancy\Console\SyncLeaseStatuses;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Policies\LeasePolicy;
use App\Modules\Tenancy\Policies\TenantPolicy;
use App\Modules\Tenancy\Queries\LeaseUnitOccupancy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class TenancyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(UnitOccupancy::class, LeaseUnitOccupancy::class);
    }

    public function boot(): void
    {
        Gate::policy(Tenant::class, TenantPolicy::class);
        Gate::policy(Lease::class, LeasePolicy::class);

        if ($this->app->runningInConsole()) {
            $this->commands([SyncLeaseStatuses::class]);
        }

        Route::middleware(PortfolioServiceProvider::LANDLORD_MIDDLEWARE)->group(__DIR__.'/routes.php');
    }
}
