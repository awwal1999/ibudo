<?php

namespace App\Modules\Billing\Actions;

use App\Models\User;
use App\Modules\Billing\Accounting\LeaseAccounts;
use App\Modules\Billing\Enums\InvoiceLineType;
use App\Modules\Billing\Enums\InvoiceStatus;
use App\Modules\Billing\Exceptions\LateFeeNotWaivableException;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\InvoiceLine;
use App\Modules\Ledger\Posting\JournalLine;
use App\Modules\Ledger\Posting\PostJournal;
use App\Modules\Tenancy\Models\Lease;
use Illuminate\Support\Facades\DB;

/**
 * Write off one unpaid late fee (pending Margaret, decision 6): mirror journal, line marked waived, invoice total
 * reduced. The line row stays, so its step is never applied again. Lock order: lease, invoice, line.
 */
final class WaiveLateFee
{
    public function __construct(
        private readonly PostJournal $post,
        private readonly LeaseAccounts $accounts,
    ) {}

    public function handle(InvoiceLine $line, User $by): InvoiceLine
    {
        return DB::transaction(function () use ($line, $by): InvoiceLine {
            $leaseId = (int) Invoice::query()->whereKey($line->invoice_id)->value('lease_id');
            $lease = Lease::query()->whereKey($leaseId)->lockForUpdate()->firstOrFail();
            $invoice = Invoice::query()->whereKey($line->invoice_id)->lockForUpdate()->firstOrFail();
            $line = InvoiceLine::query()->whereKey($line->id)->lockForUpdate()->firstOrFail();

            if ($line->type !== InvoiceLineType::LateFee) {
                throw new LateFeeNotWaivableException('Only late fees can be waived.');
            }

            if ($line->isWaived()) {
                throw new LateFeeNotWaivableException('This late fee is already waived.');
            }

            if ($invoice->status === InvoiceStatus::Void) {
                throw new LateFeeNotWaivableException('This invoice is void.');
            }

            // Allocation pays rent and dues first, so an unpaid fee line also guarantees paid_amount <= new total.
            if (! $line->paid_amount->isZero()) {
                throw new LateFeeNotWaivableException('Payments are applied to this late fee. Reverse a payment first.');
            }

            $this->post->handle("Invoice #{$invoice->id} late fee {$line->late_fee_seq} waived", $lease->landlord_id, $invoice, [
                JournalLine::debit($this->accounts->payable($lease), $line->amount),
                JournalLine::credit($this->accounts->receivable($lease), $line->amount),
            ]);

            $line->forceFill(['waived_at' => now(), 'waived_by_user_id' => $by->id])->save();

            $invoice->total = $invoice->total->subtract($line->amount);
            $invoice->refreshStatus();

            return $line->setRelation('invoice', $invoice);
        });
    }
}
