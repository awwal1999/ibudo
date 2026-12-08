<?php

namespace App\Modules\Payments;

use App\Modules\Billing\Events\InvoicesIssued;
use App\Modules\Payments\Listeners\AllocateAfterInvoicesIssued;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Policies\PaymentPolicy;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class PaymentsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Gate::policy(Payment::class, PaymentPolicy::class);

        // Stable alias for append-only journals.reference_type (never a class name).
        Relation::morphMap(['payment' => Payment::class]);

        Event::listen(InvoicesIssued::class, AllocateAfterInvoicesIssued::class);
    }
}
