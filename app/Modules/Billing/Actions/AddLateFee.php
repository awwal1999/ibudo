<?php

namespace App\Modules\Billing\Actions;

use App\Modules\Admin\Audit\AuditLogger;
use App\Modules\Billing\Accounting\LeaseAccounts;
use App\Modules\Billing\Enums\InvoiceLineType;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\InvoiceLine;
use App\Modules\Ledger\Posting\JournalLine;
use App\Modules\Ledger\Posting\PostJournal;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Money;
use Carbon\CarbonImmutable;

/**
 * Adds late-fee step $seq to an invoice: a late_fee line, a larger total, Dr receivable / Cr payable, and a
 * system audit row. The caller holds the lease and invoice locks (ProcessOverdueInvoices).
 */
final class AddLateFee
{
    public function __construct(
        private readonly PostJournal $post,
        private readonly LeaseAccounts $accounts,
        private readonly AuditLogger $audit,
    ) {}

    public function handle(Lease $lease, Invoice $invoice, int $seq, Money $amount, CarbonImmutable $today): InvoiceLine
    {
        $before = $invoice->total->amount;

        $line = new InvoiceLine;
        $line->forceFill([
            'invoice_id' => $invoice->id,
            'type' => InvoiceLineType::LateFee,
            'name' => $seq === 1 ? 'Late fee' : "Late fee {$seq}",
            'amount' => $amount,
            'paid_amount' => Money::zero($amount->currency),
            'late_fee_seq' => $seq,
        ])->save();

        $invoice->total = $invoice->total->add($amount);
        $invoice->refreshStatus($today);

        $this->post->handle("Invoice #{$invoice->id} late fee {$seq}", $lease->landlord_id, $invoice, [
            JournalLine::debit($this->accounts->receivable($lease), $amount),
            JournalLine::credit($this->accounts->payable($lease), $amount),
        ]);

        // The daily job applies fees, so there is no signed-in actor (actor_user_id stays null).
        $this->audit->record('invoice.late_fee_applied', $invoice, ['total' => $before], [
            'line_id' => $line->id,
            'late_fee_seq' => $seq,
            'amount' => $amount->amount,
            'total' => $invoice->total->amount,
            'currency' => $amount->currency,
        ], $lease->landlord_id);

        return $line;
    }
}
