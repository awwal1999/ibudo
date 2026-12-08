<?php

namespace App\Modules\Payments\Actions;

use App\Models\User;
use App\Modules\Billing\Accounting\LeaseAccounts;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\InvoiceLine;
use App\Modules\Ledger\Posting\JournalLine;
use App\Modules\Ledger\Posting\PostJournal;
use App\Modules\Payments\Allocation\AllocateLeasePayments;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\PaymentNotReversibleException;
use App\Modules\Payments\History\PaymentHistory;
use App\Modules\Payments\Models\Payment;
use App\Modules\Tenancy\Models\Lease;
use App\Support\BusinessDate;
use Illuminate\Support\Facades\DB;

/**
 * Undo a recorded payment: release its allocations, post the mirror journal, mark it reversed, then let other
 * credit flow into the freed lines.
 */
final class ReversePayment
{
    public function __construct(
        private readonly PostJournal $post,
        private readonly LeaseAccounts $accounts,
        private readonly AllocateLeasePayments $allocate,
        private readonly PaymentHistory $history,
    ) {}

    public function handle(Payment $payment, string $reason, User $by): Payment
    {
        return DB::transaction(function () use ($payment, $reason, $by): Payment {
            $lease = Lease::query()->whereKey($payment->lease_id)->lockForUpdate()->firstOrFail();
            $payment = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($payment->status !== PaymentStatus::Succeeded) {
                throw new PaymentNotReversibleException;
            }

            $allocations = $payment->allocations()->get();

            foreach ($allocations as $allocation) {
                InvoiceLine::query()->whereKey($allocation->invoice_line_id)->decrement('paid_amount', $allocation->amount);
            }

            $invoiceIds = InvoiceLine::query()
                ->whereIn('id', $allocations->pluck('invoice_line_id'))
                ->distinct()
                ->pluck('invoice_id');

            $payment->allocations()->delete();

            Invoice::query()->whereKey($invoiceIds)->get()->each(fn (Invoice $invoice) => $invoice->syncPaid());

            $this->post->handle("Offline payment #{$payment->id} reversed", $lease->landlord_id, $payment, [
                JournalLine::debit($this->accounts->receivable($lease), $payment->amount),
                JournalLine::credit($this->accounts->payable($lease), $payment->amount),
            ]);

            $payment->forceFill([
                'status' => PaymentStatus::Reversed,
                'reversed_at' => now(),
                'reversed_by_user_id' => $by->id,
                'reversal_reason' => $reason,
            ])->save();

            $this->history->reverse($payment, $invoiceIds);
            $this->allocate->handle($lease->id);

            // Invoices this payment had paid may be past due again: record overdue now, not at tonight's run.
            foreach (Invoice::query()->with('lease')->whereKey($invoiceIds)->orderBy('id')->get() as $invoice) {
                $this->history->recordOverdue($invoice, BusinessDate::today());
            }

            return $payment;
        });
    }
}
