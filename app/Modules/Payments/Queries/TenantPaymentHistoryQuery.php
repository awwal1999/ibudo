<?php

namespace App\Modules\Payments\Queries;

use App\Modules\Payments\Enums\PaymentEventKind;
use App\Modules\Payments\Models\TenantPaymentEvent;
use App\Modules\Portfolio\Access\AccessScope;
use App\Modules\Tenancy\Contracts\TenantPaymentHistory;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;

final class TenantPaymentHistoryQuery implements TenantPaymentHistory
{
    public const RECENT = 12;

    public function for(Tenant $tenant, AccessScope $scope): array
    {
        $events = TenantPaymentEvent::query()
            ->where('tenant_payment_events.landlord_id', $scope->landlordId)
            ->where('tenant_payment_events.tenant_id', $tenant->id)
            ->whereNull('tenant_payment_events.reversed_at')
            ->whereIn('tenant_payment_events.lease_id', Lease::query()->visibleTo($scope)->notCancelled()->select('leases.id'));

        $late = (clone $events)->where('kind', PaymentEventKind::Late->value);
        $lateCount = (clone $late)->count();
        $lateDays = (int) (clone $late)->sum('days_late');

        return [
            'on_time' => (clone $events)->where('kind', PaymentEventKind::OnTime->value)->count(),
            'late' => $lateCount,
            // Display only (days, not money), one decimal.
            'average_days_late' => $lateCount === 0 ? null : number_format($lateDays / $lateCount, 1),
            'events' => array_values((clone $events)
                ->with('lease.unit.property')
                ->orderByDesc('occurred_on')
                ->orderByDesc('id')
                ->limit(self::RECENT)
                ->get()
                ->map(fn (TenantPaymentEvent $event) => [
                    'id' => $event->id,
                    'kind' => $event->kind->value,
                    'kind_label' => $event->kind->label(),
                    'days_late' => $event->days_late,
                    'amount' => $event->amount,
                    'occurred_on' => $event->occurred_on->toDateString(),
                    'lease_id' => $event->lease_id,
                    'unit_label' => $event->lease->unit->label,
                    'property_name' => $event->lease->unit->property->name,
                ])
                ->all()),
        ];
    }
}
