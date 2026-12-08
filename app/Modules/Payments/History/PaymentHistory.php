<?php

namespace App\Modules\Payments\History;

use App\Modules\Billing\Enums\InvoiceStatus;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Payments\Enums\PaymentEventKind;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\TenantPaymentEvent;
use App\Support\Money;
use Carbon\CarbonImmutable;

/**
 * The only writer of tenant_payment_events (pending Margaret, decision 7). Callers hold the lease lock.
 */
final class PaymentHistory
{
    /**
     * Money from payments reached an invoice in one allocation run. The share that completes the invoice records
     * on_time (paid_on <= due_on) or late (days_late = paid_on - due_on); every other share records partial. An
     * on_time completion sets reversed_at on the invoice's live overdue event (it was never really overdue).
     *
     * @param  list<array{payment_id: int, paid_on: string, amount: int}>  $shares  in allocation order
     */
    public function recordAllocation(Invoice $invoice, array $shares): void
    {
        $settled = $invoice->status === InvoiceStatus::Paid;
        $last = count($shares) - 1;

        foreach ($shares as $i => $share) {
            $daysLate = max(0, self::daysBetween($invoice->due_on->toDateString(), $share['paid_on']));
            $kind = match (true) {
                ! $settled || $i !== $last => PaymentEventKind::Partial,
                $daysLate === 0 => PaymentEventKind::OnTime,
                default => PaymentEventKind::Late,
            };

            $this->write($invoice, $kind, $share['payment_id'], $daysLate, $share['amount'], $share['paid_on']);

            if ($kind === PaymentEventKind::OnTime) {
                // Paid on time after all (often recorded late, or a backdated lease): the overdue flag was wrong.
                TenantPaymentEvent::query()
                    ->where('invoice_id', $invoice->id)
                    ->where('kind', PaymentEventKind::Overdue->value)
                    ->whereNull('reversed_at')
                    ->update(['reversed_at' => now()]);
            }
        }
    }

    /**
     * The invoice is overdue: record it once (one live overdue event per invoice), amount = what is still owed.
     */
    public function recordOverdue(Invoice $invoice, CarbonImmutable $today): void
    {
        if ($invoice->status !== InvoiceStatus::Overdue) {
            return;
        }

        $exists = TenantPaymentEvent::query()
            ->where('invoice_id', $invoice->id)
            ->where('kind', PaymentEventKind::Overdue->value)
            ->whereNull('reversed_at')
            ->exists();

        if ($exists) {
            return;
        }

        $day = $today->toDateString();
        $this->write($invoice, PaymentEventKind::Overdue, null, max(0, self::daysBetween($invoice->due_on->toDateString(), $day)), $invoice->outstanding()->amount, $day);
    }

    /**
     * A reversed payment's events stop counting. The invoices it had paid are unpaid again, so their completion
     * (on_time or late) events stop counting too, whichever payment wrote them: at most one live completion per
     * invoice, none while it is unpaid. Re-allocation then records a fresh completion if credit settles it. Rows are
     * never deleted. Call after the invoices are re-synced and before re-allocation.
     *
     * @param  iterable<int>  $invoiceIds  invoices the payment had money on
     */
    public function reverse(Payment $payment, iterable $invoiceIds): void
    {
        TenantPaymentEvent::query()
            ->where('payment_id', $payment->id)
            ->whereNull('reversed_at')
            ->update(['reversed_at' => now()]);

        $reopened = Invoice::query()
            ->whereKey(collect($invoiceIds)->all())
            ->where('status', '!=', InvoiceStatus::Paid->value)
            ->pluck('id');

        TenantPaymentEvent::query()
            ->whereIn('invoice_id', $reopened)
            ->whereIn('kind', [PaymentEventKind::OnTime->value, PaymentEventKind::Late->value])
            ->whereNull('reversed_at')
            ->update(['reversed_at' => now()]);
    }

    private function write(Invoice $invoice, PaymentEventKind $kind, ?int $paymentId, int $daysLate, int $amount, string $occurredOn): void
    {
        $event = new TenantPaymentEvent;
        $event->forceFill([
            'landlord_id' => $invoice->landlord_id,
            'tenant_id' => $invoice->lease->tenant_id,
            'lease_id' => $invoice->lease_id,
            'invoice_id' => $invoice->id,
            'payment_id' => $paymentId,
            'kind' => $kind,
            'days_late' => $daysLate,
            'amount' => Money::of($amount, $invoice->total->currency),
            'occurred_on' => $occurredOn,
        ])->save();
    }

    /**
     * Whole days from $from to $to (both Y-m-d), parsed the same way so no timezone offset sneaks in.
     */
    private static function daysBetween(string $from, string $to): int
    {
        return (int) CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to), false);
    }
}
