<?php

namespace App\Modules\Tenancy\Enums;

/**
 * Where billing starts for a new lease. The date is always computed server-side and is a period boundary.
 * Upcoming leases only allow LeaseStart. Leases that already started must choose explicitly (no default).
 */
enum BillingStart: string
{
    case LeaseStart = 'lease_start';
    case CurrentPeriod = 'current_period';
    case NextPeriod = 'next_period';

    public function label(): string
    {
        return match ($this) {
            self::LeaseStart => 'Bill every period from the lease start',
            self::CurrentPeriod => 'Bill from the current period (earlier periods are settled)',
            self::NextPeriod => 'Tenant has paid for the current period',
        };
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $start) => ['value' => $start->value, 'label' => $start->label()], self::cases());
    }
}
