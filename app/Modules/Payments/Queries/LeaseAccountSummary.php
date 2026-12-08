<?php

namespace App\Modules\Payments\Queries;

use App\Modules\Billing\Accounting\LeaseAccounts;
use App\Modules\Billing\Enums\InvoiceStatus;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentAllocation;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

final class LeaseAccountSummary
{
    public function __construct(private readonly LeaseAccounts $accounts) {}

    /**
     * balance: ledger receivable (positive owes, negative credit); outstanding: unpaid open invoices;
     * credit: unallocated payment money. Invariant: balance = outstanding - credit.
     *
     * @return array{balance: Money, outstanding: Money, credit: Money}
     */
    public function for(Lease $lease): array
    {
        $currency = $lease->rent->currency;

        $outstanding = (int) Invoice::query()
            ->where('lease_id', $lease->id)
            ->whereIn('status', [InvoiceStatus::Open->value, InvoiceStatus::PartiallyPaid->value])
            ->sum(DB::raw('total - paid_amount'));

        $succeeded = Payment::query()->where('lease_id', $lease->id)->where('status', PaymentStatus::Succeeded->value);
        $paid = (int) (clone $succeeded)->sum('amount');
        $allocated = (int) PaymentAllocation::query()->whereIn('payment_id', (clone $succeeded)->select('id'))->sum('amount');

        return [
            'balance' => $this->accounts->receivableBalance($lease),
            'outstanding' => Money::of($outstanding, $currency),
            'credit' => Money::of($paid - $allocated, $currency),
        ];
    }
}
