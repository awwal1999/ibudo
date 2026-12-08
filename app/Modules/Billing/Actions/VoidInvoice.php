<?php

namespace App\Modules\Billing\Actions;

use App\Models\User;
use App\Modules\Billing\Accounting\LeaseAccounts;
use App\Modules\Billing\Enums\InvoiceStatus;
use App\Modules\Billing\Exceptions\InvoiceNotVoidableException;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Ledger\Posting\JournalLine;
use App\Modules\Ledger\Posting\PostJournal;
use App\Modules\Tenancy\Models\Lease;
use Illuminate\Support\Facades\DB;

/**
 * Cancel an unpaid invoice with a mirror journal. The lease row lock serializes against allocation, so
 * paid_amount cannot change between the check and the void.
 */
final class VoidInvoice
{
    public function __construct(
        private readonly PostJournal $post,
        private readonly LeaseAccounts $accounts,
    ) {}

    public function handle(Invoice $invoice, User $by): Invoice
    {
        return DB::transaction(function () use ($invoice, $by): Invoice {
            $lease = Lease::query()->whereKey($invoice->lease_id)->lockForUpdate()->firstOrFail();
            $invoice = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if ($invoice->status === InvoiceStatus::Void) {
                throw new InvoiceNotVoidableException('This invoice is already void.');
            }

            if (! $invoice->paid_amount->isZero()) {
                throw new InvoiceNotVoidableException('Only invoices with no payments applied can be voided. Reverse the payments first.');
            }

            $this->post->handle("Invoice #{$invoice->id} voided", $lease->landlord_id, $invoice, [
                JournalLine::debit($this->accounts->payable($lease), $invoice->total),
                JournalLine::credit($this->accounts->receivable($lease), $invoice->total),
            ]);

            $invoice->forceFill([
                'status' => InvoiceStatus::Void,
                'voided_at' => now(),
                'voided_by_user_id' => $by->id,
            ])->save();

            return $invoice;
        });
    }
}
