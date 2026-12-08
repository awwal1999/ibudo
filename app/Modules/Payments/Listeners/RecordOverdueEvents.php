<?php

namespace App\Modules\Payments\Listeners;

use App\Modules\Billing\Events\OverdueInvoicesFound;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Payments\History\PaymentHistory;
use Carbon\CarbonImmutable;

/**
 * Runs inside the daily overdue transaction (lease locked). Idempotent: PaymentHistory skips invoices that already
 * have a live overdue event.
 */
final class RecordOverdueEvents
{
    public function __construct(private readonly PaymentHistory $history) {}

    public function handle(OverdueInvoicesFound $event): void
    {
        $today = CarbonImmutable::parse($event->today);

        foreach (Invoice::query()->with('lease')->whereKey($event->invoiceIds)->orderBy('id')->get() as $invoice) {
            $this->history->recordOverdue($invoice, $today);
        }
    }
}
