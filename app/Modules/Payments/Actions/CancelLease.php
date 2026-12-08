<?php

namespace App\Modules\Payments\Actions;

use App\Models\User;
use App\Modules\Billing\Actions\VoidInvoice;
use App\Modules\Billing\Enums\InvoiceStatus;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\LeaseNotCancellableException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Models\Lease;
use App\Support\BusinessDate;
use Illuminate\Support\Facades\DB;

/**
 * Undo a lease created by mistake: void its invoices (normal void journals) and make it zero-length
 * (terminated_on = starts_on - 1 day), all in one transaction. Only while the lease is upcoming or still in its
 * first rent period and has no succeeded payments, so it cannot be used to write off arrears.
 */
final class CancelLease
{
    public function __construct(private readonly VoidInvoice $voidInvoice) {}

    /**
     * @return list<int> ids of the invoices voided
     */
    public function handle(Lease $lease, User $by): array
    {
        return DB::transaction(function () use ($lease, $by): array {
            $locked = Lease::query()->whereKey($lease->id)->lockForUpdate()->firstOrFail();

            if ($locked->isCancelled()) {
                throw new LeaseNotCancellableException('This lease is already cancelled.');
            }

            if (BusinessDate::today()->toDateString() > $locked->firstPeriodEnd()->toDateString()) {
                throw new LeaseNotCancellableException('Only a lease that has not started or is still in its first rent period can be cancelled.');
            }

            $hasPayments = Payment::query()
                ->where('lease_id', $locked->id)
                ->where('status', PaymentStatus::Succeeded->value)
                ->exists();

            if ($hasPayments) {
                throw new LeaseNotCancellableException("Reverse this lease's payments before cancelling it.");
            }

            // No succeeded payments means no allocations, so every remaining invoice is unpaid and voidable.
            $voided = [];

            foreach (Invoice::query()->where('lease_id', $locked->id)->where('status', '!=', InvoiceStatus::Void->value)->orderBy('id')->get() as $invoice) {
                $this->voidInvoice->handle($invoice, $by);
                $voided[] = $invoice->id;
            }

            $locked->forceFill([
                'status' => LeaseStatus::Ended,
                'ended_at' => now(),
                'terminated_on' => $locked->starts_on->subDay(),
            ])->save();

            $lease->refresh();

            return $voided;
        });
    }
}
