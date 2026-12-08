<?php

namespace App\Modules\Billing\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched by the daily overdue run inside its transaction (lease row locked) with EVERY overdue invoice of the
 * lease, not only newly marked ones, so invoices issued already overdue are covered. Listeners must be idempotent.
 */
final class OverdueInvoicesFound
{
    use Dispatchable;

    /**
     * @param  list<int>  $invoiceIds
     * @param  string  $today  Y-m-d (Lagos) the run used
     */
    public function __construct(
        public readonly int $leaseId,
        public readonly array $invoiceIds,
        public readonly string $today,
    ) {}
}
