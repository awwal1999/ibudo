<?php

namespace App\Modules\Payments\Listeners;

use App\Modules\Billing\Events\InvoicesIssued;
use App\Modules\Payments\Allocation\AllocateLeasePayments;

final class AllocateAfterInvoicesIssued
{
    public function __construct(private readonly AllocateLeasePayments $allocate) {}

    public function handle(InvoicesIssued $event): void
    {
        $this->allocate->handle($event->leaseId);
    }
}
