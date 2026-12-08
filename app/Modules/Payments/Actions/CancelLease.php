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
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Undo a lease created by mistake: void its invoices (normal void journals) and make it zero-length
 * (terminated_on = starts_on - 1 day), all in one transaction. Only while the lease is upcoming, still in its
 * first rent period or added in the last 7 days (a backdated lease entered by mistake), and has no succeeded
 * payments, so it cannot be used to write off arrears.
 */
final class CancelLease
{
    public function __construct(private readonly VoidInvoice $voidInvoice) {}

    /** Days after a lease is added (Lagos date of created_at) during which it can still be cancelled. */
    public const GRACE_DAYS = 7;

    /**
     * Why the lease cannot be cancelled, or null when it can. The single eligibility rule for the action and the UI.
     */
    public static function refusal(Lease $lease): ?string
    {
        if ($lease->isCancelled()) {
            return 'This lease is already cancelled.';
        }

        $today = BusinessDate::today()->toDateString();
        $addedOn = $lease->created_at?->copy()->setTimezone((string) config('ibudo.timezone'))->toDateString();
        $inWindow = $today < $lease->starts_on->toDateString()
            || $today <= $lease->firstPeriodEnd()->toDateString()
            || ($addedOn !== null && $today <= CarbonImmutable::parse($addedOn)->addDays(self::GRACE_DAYS)->toDateString());

        if (! $inWindow) {
            return 'Only a lease that has not started, is still in its first rent period or was added in the last 7 days can be cancelled.';
        }

        $hasPayments = Payment::query()
            ->where('lease_id', $lease->id)
            ->where('status', PaymentStatus::Succeeded->value)
            ->exists();

        return $hasPayments ? "Reverse this lease's payments before cancelling it." : null;
    }

    /**
     * @return list<int> ids of the invoices voided
     */
    public function handle(Lease $lease, User $by): array
    {
        return DB::transaction(function () use ($lease, $by): array {
            $locked = Lease::query()->whereKey($lease->id)->lockForUpdate()->firstOrFail();

            $refusal = self::refusal($locked);

            if ($refusal !== null) {
                throw new LeaseNotCancellableException($refusal);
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
