<?php

namespace App\Modules\Payments;

use App\Modules\Billing\Events\InvoicesIssued;
use App\Modules\Billing\Events\OverdueInvoicesFound;
use App\Modules\Payments\Listeners\AllocateAfterInvoicesIssued;
use App\Modules\Payments\Listeners\RecordOverdueEvents;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Policies\PaymentPolicy;
use App\Modules\Payments\Queries\TenantPaymentHistoryQuery;
use App\Modules\Portfolio\PortfolioServiceProvider;
use App\Modules\Tenancy\Contracts\TenantPaymentHistory;
use App\Modules\Tenancy\TenancyServiceProvider;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class PaymentsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(TenantPaymentHistory::class, TenantPaymentHistoryQuery::class);
    }

    public function boot(): void
    {
        Gate::policy(Payment::class, PaymentPolicy::class);

        // Stable alias for append-only journals.reference_type (never a class name).
        Relation::morphMap(['payment' => Payment::class]);

        Event::listen(InvoicesIssued::class, AllocateAfterInvoicesIssued::class);
        Event::listen(OverdueInvoicesFound::class, RecordOverdueEvents::class);

        Route::middleware(PortfolioServiceProvider::LANDLORD_MIDDLEWARE)->group(__DIR__.'/routes.php');
        Route::middleware(TenancyServiceProvider::TENANT_MIDDLEWARE)->group(__DIR__.'/routes-tenant.php');
    }
}
