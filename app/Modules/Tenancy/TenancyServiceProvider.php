<?php

namespace App\Modules\Tenancy;

use App\Modules\Identity\Enums\Role;
use App\Modules\Identity\Invites\InviteHandlers;
use App\Modules\Portfolio\Contracts\UnitOccupancy;
use App\Modules\Portfolio\PortfolioServiceProvider;
use App\Modules\Tenancy\Console\SyncLeaseStatuses;
use App\Modules\Tenancy\Contracts\TenantPaymentHistory;
use App\Modules\Tenancy\Invites\TenantInviteHandler;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Policies\LeasePolicy;
use App\Modules\Tenancy\Policies\TenantPolicy;
use App\Modules\Tenancy\Queries\LeaseUnitOccupancy;
use App\Modules\Tenancy\Queries\NoPaymentHistory;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class TenancyServiceProvider extends ServiceProvider
{
    /** @var list<string> */
    public const TENANT_MIDDLEWARE = ['web', 'auth', 'phone.verified', 'active.role:tenant'];

    public function register(): void
    {
        $this->app->bind(UnitOccupancy::class, LeaseUnitOccupancy::class);
        // Null default; the Payments module (registered later) binds the real history.
        $this->app->bind(TenantPaymentHistory::class, NoPaymentHistory::class);
    }

    public function boot(): void
    {
        Gate::policy(Tenant::class, TenantPolicy::class);
        Gate::policy(Lease::class, LeasePolicy::class);

        $this->app->make(InviteHandlers::class)->register(Role::Tenant, TenantInviteHandler::class);

        if ($this->app->runningInConsole()) {
            $this->commands([SyncLeaseStatuses::class]);
        }

        Route::middleware(PortfolioServiceProvider::LANDLORD_MIDDLEWARE)->group(__DIR__.'/routes.php');
        Route::middleware(self::TENANT_MIDDLEWARE)->group(__DIR__.'/routes-tenant.php');
    }
}
