<?php

namespace App\Modules\Payments\Allocation;

use App\Modules\Billing\Enums\InvoiceLineType;
use App\Modules\Billing\Enums\InvoiceStatus;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\InvoiceLine;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\History\PaymentHistory;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentAllocation;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Applies unallocated money of succeeded payments (oldest paid_on, then id) to unpaid lines (invoice due_on, then
 * invoice id, then rent, dues, late fee, one-off, then line id; waived lines skipped). Incremental and idempotent.
 * Each payment's share of each invoice becomes one tenant payment event.
 */
final class AllocateLeasePayments
{
    public function __construct(private readonly PaymentHistory $history) {}

    public function handle(int $leaseId): void
    {
        DB::transaction(function () use ($leaseId): void {
            $lease = Lease::query()->whereKey($leaseId)->lockForUpdate()->firstOrFail();
            $currency = $lease->rent->currency;

            /** @var list<array{id: int, paid_on: string, left: int}> $credits */
            $credits = array_values(Payment::query()
                ->where('lease_id', $leaseId)
                ->where('status', PaymentStatus::Succeeded->value)
                ->withSum('allocations', 'amount')
                ->orderBy('paid_on')
                ->orderBy('id')
                ->get()
                ->map(fn (Payment $payment) => [
                    'id' => $payment->id,
                    'paid_on' => $payment->paid_on->toDateString(),
                    'left' => $payment->amount->amount - (int) $payment->getAttribute('allocations_sum_amount'),
                ])
                ->filter(fn (array $credit) => $credit['left'] > 0)
                ->all());

            if ($credits === []) {
                return;
            }

            $lines = InvoiceLine::query()
                ->select('invoice_lines.*')
                ->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')
                ->where('invoices.lease_id', $leaseId)
                ->whereIn('invoices.status', InvoiceStatus::unpaidValues())
                ->whereColumn('invoice_lines.paid_amount', '<', 'invoice_lines.amount')
                ->whereNull('invoice_lines.waived_at')
                ->orderBy('invoices.due_on')
                ->orderBy('invoices.id')
                ->orderByRaw(InvoiceLineType::orderSql('invoice_lines.type'))
                ->orderBy('invoice_lines.id')
                ->get();

            /** @var array<int, array<int, array{payment_id: int, paid_on: string, amount: int}>> $shares invoice id => payment id => share, in allocation order */
            $shares = [];
            $index = 0;
            $count = count($credits);

            foreach ($lines as $line) {
                $need = $line->amount->amount - $line->paid_amount->amount;
                $applied = 0;

                while ($need > 0 && $index < $count) {
                    $take = min($need, $credits[$index]['left']);
                    $paymentId = $credits[$index]['id'];

                    $allocation = new PaymentAllocation;
                    $allocation->forceFill([
                        'payment_id' => $paymentId,
                        'invoice_line_id' => $line->id,
                        'amount' => $take,
                    ])->save();

                    $shares[$line->invoice_id][$paymentId] ??= ['payment_id' => $paymentId, 'paid_on' => $credits[$index]['paid_on'], 'amount' => 0];
                    $shares[$line->invoice_id][$paymentId]['amount'] += $take;

                    $credits[$index]['left'] -= $take;
                    $need -= $take;
                    $applied += $take;

                    if ($credits[$index]['left'] === 0) {
                        $index++;
                    }
                }

                if ($applied > 0) {
                    $line->paid_amount = $line->paid_amount->add(Money::of($applied, $currency));
                    $line->save();
                }

                if ($index >= $count) {
                    break;
                }
            }

            foreach (Invoice::query()->with('lease')->whereKey(array_keys($shares))->orderBy('due_on')->orderBy('id')->get() as $invoice) {
                $invoice->syncPaid();
                $this->history->recordAllocation($invoice, array_values($shares[$invoice->id]));
            }
        });
    }
}
