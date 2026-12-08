<?php

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Enums\InvoiceLineType;
use App\Modules\Billing\Enums\InvoiceStatus;
use App\Modules\Billing\Events\OverdueInvoicesFound;
use App\Modules\Billing\LateFees\LateFeeRule;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\InvoiceLine;
use App\Modules\Tenancy\Models\Lease;
use App\Support\BusinessDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class ProcessOverdueInvoices
{
    public function __construct(
        private readonly LateFeeRule $rule,
        private readonly AddLateFee $addLateFee,
    ) {}

    /**
     * Mark the lease's unpaid past-due invoices overdue and add the late fees that are due (pending Margaret,
     * decisions 1, 3, 4 and 5). Idempotent: locks the lease, then its invoices; fee steps already applied (waived
     * ones included) are skipped. An ended lease keeps accruing; paid and void invoices are never selected.
     *
     * @return array{overdue: int, late_fees: int} invoices newly marked overdue, fees added
     */
    public function handle(Lease $lease, ?CarbonImmutable $today = null): array
    {
        $today ??= BusinessDate::today();

        return DB::transaction(function () use ($lease, $today): array {
            $lease = Lease::query()->whereKey($lease->id)->lockForUpdate()->firstOrFail();

            $invoices = Invoice::query()
                ->where('lease_id', $lease->id)
                ->whereIn('status', InvoiceStatus::unpaidValues())
                ->where('due_on', '<', $today->toDateString())
                ->orderBy('due_on')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $marked = 0;
            $fees = 0;

            foreach ($invoices as $invoice) {
                if ($invoice->status !== InvoiceStatus::Overdue) {
                    $invoice->refreshStatus($today);
                    $marked += $invoice->status === InvoiceStatus::Overdue ? 1 : 0;
                }

                // A cancelled lease only has void invoices; the check keeps fees off it regardless.
                if ($invoice->status === InvoiceStatus::Overdue && ! $lease->isCancelled()) {
                    $fees += $this->applyLateFees($lease, $invoice, $today);
                }
            }

            $overdue = array_values($invoices
                ->filter(fn (Invoice $invoice) => $invoice->status === InvoiceStatus::Overdue)
                ->map(fn (Invoice $invoice) => $invoice->id)
                ->all());

            if ($overdue !== []) {
                OverdueInvoicesFound::dispatch($lease->id, $overdue, $today->toDateString());
            }

            return ['overdue' => $marked, 'late_fees' => $fees];
        });
    }

    private function applyLateFees(Lease $lease, Invoice $invoice, CarbonImmutable $today): int
    {
        $due = $this->rule->stepsDue($lease, $invoice, $today);
        $applied = (int) InvoiceLine::query()
            ->where('invoice_id', $invoice->id)
            ->where('type', InvoiceLineType::LateFee->value)
            ->max('late_fee_seq');
        $added = 0;

        for ($seq = $applied + 1; $seq <= $due; $seq++) {
            $amount = $this->rule->amount($lease, $invoice);

            if ($amount === null) {
                break;
            }

            $this->addLateFee->handle($lease, $invoice, $seq, $amount, $today);
            $added++;
        }

        return $added;
    }
}
