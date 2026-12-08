<?php

namespace App\Modules\Billing;

use App\Modules\Billing\Console\GenerateInvoicesCommand;
use App\Modules\Billing\Console\MarkOverdueInvoicesCommand;
use App\Modules\Billing\Listeners\GenerateInvoicesForNewLease;
use App\Modules\Billing\Models\ChargeTemplate;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Policies\ChargeTemplatePolicy;
use App\Modules\Billing\Policies\InvoicePolicy;
use App\Modules\Portfolio\PortfolioServiceProvider;
use App\Modules\Tenancy\Events\LeaseCreated;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class BillingServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Stable alias for append-only journals.reference_type (never a class name).
        Relation::morphMap(['invoice' => Invoice::class]);

        Gate::policy(Invoice::class, InvoicePolicy::class);
        Gate::policy(ChargeTemplate::class, ChargeTemplatePolicy::class);

        Event::listen(LeaseCreated::class, GenerateInvoicesForNewLease::class);

        if ($this->app->runningInConsole()) {
            $this->commands([GenerateInvoicesCommand::class, MarkOverdueInvoicesCommand::class]);
        }

        Route::middleware(PortfolioServiceProvider::LANDLORD_MIDDLEWARE)->group(__DIR__.'/routes.php');
    }
}
