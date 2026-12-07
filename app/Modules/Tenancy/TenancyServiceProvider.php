<?php

namespace App\Modules\Tenancy;

use App\Modules\Portfolio\PortfolioServiceProvider;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Policies\TenantPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class TenancyServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Gate::policy(Tenant::class, TenantPolicy::class);

        Route::middleware(PortfolioServiceProvider::LANDLORD_MIDDLEWARE)->group(__DIR__.'/routes.php');
    }
}
