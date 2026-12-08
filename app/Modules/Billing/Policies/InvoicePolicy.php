<?php

namespace App\Modules\Billing\Policies;

use App\Models\User;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Tenancy\Models\Lease;

class InvoicePolicy
{
    public function __construct(private readonly LeaseCharges $charges) {}

    /**
     * Add a one-off charge (a standalone invoice) to the lease.
     */
    public function create(User $user, Lease $lease): bool
    {
        return ! $lease->isCancelled() && $this->charges->allowed($user, $lease);
    }

    public function voidInvoice(User $user, Invoice $invoice): bool
    {
        return $this->charges->allowed($user, $invoice->lease);
    }
}
