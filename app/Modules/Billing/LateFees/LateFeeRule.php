<?php

namespace App\Modules\Billing\LateFees;

use App\Modules\Billing\Enums\InvoiceKind;
use App\Modules\Billing\Enums\InvoiceLineType;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\InvoiceLine;
use App\Modules\Tenancy\Enums\LateFeeType;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * When late fees are due on an invoice and how much each one is (pending Margaret, decisions 3 and 4).
 */
final class LateFeeRule
{
    /** Defensive cap, same as LeaseSchedule (100 years of monthly periods). */
    public const MAX_STEPS = 1200;

    /**
     * Late-fee steps due on $invoice by $today. 0 for one-off invoices, leases without a late fee, or while
     * today <= due_on + grace days; 1 after that; with a recurring fee one more each time a further lease period
     * passes, counted from (due_on + grace days) with addMonthsNoOverflow (no drift).
     */
    public function stepsDue(Lease $lease, Invoice $invoice, CarbonImmutable $today): int
    {
        if ($invoice->kind !== InvoiceKind::Period || ! $lease->lateFee()->isOn()) {
            return 0;
        }

        $anchor = $invoice->due_on->addDays($lease->late_fee_grace_days);
        $day = $today->toDateString();

        if ($day <= $anchor->toDateString()) {
            return 0;
        }

        if (! $lease->late_fee_recurring) {
            return 1;
        }

        $months = $lease->period->months();
        $steps = 1;

        while ($steps < self::MAX_STEPS && $day > $anchor->addMonthsNoOverflow($steps * $months)->toDateString()) {
            $steps++;
        }

        return $steps;
    }

    /**
     * The next fee, or null when nothing applies. No fee of any type while only late fees are unpaid (rent and dues
     * settled), so fees never pile up on fees. Flat: the amount. Percent: bps of what is still unpaid on the
     * invoice's other lines (late fees excluded), rounded half up with a 1 kobo minimum.
     */
    public function amount(Lease $lease, Invoice $invoice): ?Money
    {
        $currency = $invoice->total->currency;
        $unpaid = (int) InvoiceLine::query()
            ->where('invoice_id', $invoice->id)
            ->where('type', '!=', InvoiceLineType::LateFee->value)
            ->sum(DB::raw('amount - paid_amount'));

        if ($unpaid <= 0) {
            return null;
        }

        return match ($lease->late_fee_type) {
            LateFeeType::None => null,
            LateFeeType::Flat => Money::of((int) $lease->late_fee_value, $currency),
            LateFeeType::Percent => $this->percentOf(Money::of($unpaid, $currency), (int) $lease->late_fee_value),
        };
    }

    private function percentOf(Money $unpaid, int $bps): Money
    {
        $fee = $unpaid->percentageBps($bps);

        return $fee->isZero() ? Money::of(1, $fee->currency) : $fee;
    }
}
