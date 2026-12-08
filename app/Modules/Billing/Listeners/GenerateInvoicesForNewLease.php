<?php

namespace App\Modules\Billing\Listeners;

use App\Modules\Billing\Actions\GenerateInvoices;
use App\Modules\Tenancy\Events\LeaseCreated;

final class GenerateInvoicesForNewLease
{
    public function __construct(private readonly GenerateInvoices $generate) {}

    public function handle(LeaseCreated $event): void
    {
        $this->generate->handle($event->lease);
    }
}
