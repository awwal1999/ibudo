<?php

namespace App\Modules\Payments\Queries;

use App\Modules\Billing\Enums\InvoiceStatus;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Portfolio\Access\AccessScope;
use App\Modules\Portfolio\Models\Landlord;
use App\Modules\Tenancy\Models\Lease;
use App\Support\BusinessDate;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Collections numbers for the landlord dashboard (pending Margaret, decision 8), limited to what the scope can see,
 * in the landlord's currency.
 */
final class CollectionsOverview
{
    public const OVERDUE_LIST_SIZE = 10;

    /**
     * @return array{month: array{label: string, expected: Money, collected: Money}, year: array{label: string, expected: Money, collected: Money}, overdue_total: Money, overdue_leases: int, overdue: list<array{lease_id: int, tenant_name: string, unit_label: string, property_name: string, outstanding: Money, days_late: int}>}
     */
    public function for(AccessScope $scope): array
    {
        $today = BusinessDate::today();
        $currency = (string) Landlord::query()->whereKey($scope->landlordId)->value('currency');
        $month = [$today->startOfMonth()->toDateString(), $today->endOfMonth()->toDateString()];
        $year = [$today->startOfYear()->toDateString(), $today->endOfYear()->toDateString()];

        $overdue = Invoice::query()
            ->visibleTo($scope)
            ->where('invoices.currency', $currency)
            ->whereIn('invoices.status', InvoiceStatus::unpaidValues())
            ->where('invoices.due_on', '<', $today->toDateString());

        return [
            'month' => [
                'label' => $today->format('F Y'),
                'expected' => $this->expected($scope, $currency, $month),
                'collected' => $this->collected($scope, $currency, $month),
            ],
            'year' => [
                'label' => $today->format('Y'),
                'expected' => $this->expected($scope, $currency, $year),
                'collected' => $this->collected($scope, $currency, $year),
            ],
            'overdue_total' => Money::of((int) (clone $overdue)->sum(DB::raw('invoices.total - invoices.paid_amount')), $currency),
            'overdue_leases' => (clone $overdue)->distinct()->count('invoices.lease_id'),
            'overdue' => $this->overdueLeases(clone $overdue, $currency, $today),
        ];
    }

    /**
     * Totals of non-void invoices due in the range (late fees included, waived fees not).
     *
     * @param  array{string, string}  $range
     */
    private function expected(AccessScope $scope, string $currency, array $range): Money
    {
        $sum = Invoice::query()
            ->visibleTo($scope)
            ->where('invoices.currency', $currency)
            ->where('invoices.status', '!=', InvoiceStatus::Void->value)
            ->whereBetween('invoices.due_on', $range)
            ->sum('invoices.total');

        return Money::of((int) $sum, $currency);
    }

    /**
     * Succeeded payments received in the range; reversed payments are not collected.
     *
     * @param  array{string, string}  $range
     */
    private function collected(AccessScope $scope, string $currency, array $range): Money
    {
        $sum = Payment::query()
            ->visibleTo($scope)
            ->where('payments.currency', $currency)
            ->where('payments.status', PaymentStatus::Succeeded->value)
            ->whereBetween('payments.paid_on', $range)
            ->sum('payments.amount');

        return Money::of((int) $sum, $currency);
    }

    /**
     * Leases with the oldest overdue invoice first.
     *
     * @param  Builder<Invoice>  $overdue
     * @return list<array{lease_id: int, tenant_name: string, unit_label: string, property_name: string, outstanding: Money, days_late: int}>
     */
    private function overdueLeases(Builder $overdue, string $currency, CarbonImmutable $today): array
    {
        $rows = $overdue->toBase()
            ->selectRaw('invoices.lease_id, sum(invoices.total - invoices.paid_amount) as outstanding, min(invoices.due_on) as oldest_due_on')
            ->groupBy('invoices.lease_id')
            ->orderBy('oldest_due_on')
            ->orderBy('invoices.lease_id')
            ->limit(self::OVERDUE_LIST_SIZE)
            ->get();

        $leases = Lease::query()
            ->with(['tenant', 'unit.property'])
            ->whereKey($rows->pluck('lease_id')->all())
            ->get()
            ->keyBy('id');
        // Both sides parsed from Y-m-d strings so the Lagos offset never shaves a day.
        $day = CarbonImmutable::parse($today->toDateString());

        return array_values($rows->map(function (object $row) use ($leases, $currency, $day): array {
            /** @var Lease $lease */
            $lease = $leases[(int) $row->lease_id];

            return [
                'lease_id' => $lease->id,
                'tenant_name' => $lease->tenant->name,
                'unit_label' => $lease->unit->label,
                'property_name' => $lease->unit->property->name,
                'outstanding' => Money::of((int) $row->outstanding, $currency),
                'days_late' => (int) CarbonImmutable::parse(substr((string) $row->oldest_due_on, 0, 10))->diffInDays($day),
            ];
        })->all());
    }
}
