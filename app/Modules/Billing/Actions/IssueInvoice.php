<?php

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Accounting\LeaseAccounts;
use App\Modules\Billing\Data\InvoiceLineData;
use App\Modules\Billing\Enums\InvoiceKind;
use App\Modules\Billing\Enums\InvoiceStatus;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\InvoiceLine;
use App\Modules\Billing\Schedule\BillingPeriod;
use App\Modules\Ledger\Posting\JournalLine;
use App\Modules\Ledger\Posting\PostJournal;
use App\Modules\Tenancy\Models\Lease;
use App\Support\BusinessDate;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Creates an invoice with its lines and posts Dr tenant receivable / Cr landlord payable for the total.
 * Callers that need idempotency (GenerateInvoices) or allocation (InvoicesIssued) handle those themselves.
 */
final class IssueInvoice
{
    public function __construct(
        private readonly PostJournal $post,
        private readonly LeaseAccounts $accounts,
    ) {}

    /**
     * @param  list<InvoiceLineData>  $lines
     * @param  CarbonImmutable|null  $today  Lagos today; defaults to BusinessDate::today()
     */
    public function handle(Lease $lease, InvoiceKind $kind, ?BillingPeriod $period, CarbonImmutable $dueOn, array $lines, ?CarbonImmutable $today = null): Invoice
    {
        if ($lines === []) {
            throw new InvalidArgumentException('An invoice needs at least one line.');
        }

        return DB::transaction(function () use ($lease, $kind, $period, $dueOn, $lines, $today): Invoice {
            $currency = $lease->rent->currency;
            $total = Money::zero($currency);

            foreach ($lines as $line) {
                $total = $total->add($line->amount);
            }

            $invoice = new Invoice;
            $invoice->forceFill([
                'landlord_id' => $lease->landlord_id,
                'lease_id' => $lease->id,
                'kind' => $kind,
                'period_start' => $period?->start,
                'period_end' => $period?->end,
                'due_on' => $dueOn,
                // A backdated invoice is already overdue when issued (one status rule everywhere).
                'status' => InvoiceStatus::for(0, $total->amount, $dueOn, $today ?? BusinessDate::today()),
                'total' => $total,
                'paid_amount' => Money::zero($currency),
                'issued_at' => now(),
            ])->save();

            foreach ($lines as $line) {
                $row = new InvoiceLine;
                $row->forceFill([
                    'invoice_id' => $invoice->id,
                    'type' => $line->type,
                    'name' => $line->name,
                    'amount' => $line->amount,
                    'paid_amount' => Money::zero($currency),
                    'charge_template_id' => $line->chargeTemplateId,
                ])->save();
            }

            $this->post->handle("Invoice #{$invoice->id} issued", $lease->landlord_id, $invoice, [
                JournalLine::debit($this->accounts->receivable($lease), $total),
                JournalLine::credit($this->accounts->payable($lease), $total),
            ]);

            return $invoice;
        });
    }
}
