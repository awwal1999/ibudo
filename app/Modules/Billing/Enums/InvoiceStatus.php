<?php

namespace App\Modules\Billing\Enums;

use Carbon\CarbonImmutable;

enum InvoiceStatus: string
{
    case Open = 'open';
    case PartiallyPaid = 'partially_paid';
    case Paid = 'paid';
    case Overdue = 'overdue';
    case Void = 'void';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Unpaid',
            self::PartiallyPaid => 'Part paid',
            self::Paid => 'Paid',
            self::Overdue => 'Overdue',
            self::Void => 'Void',
        };
    }

    /**
     * The one status rule (pending Margaret, decision 1). Paid when nothing is left; overdue when money is left
     * and today (Lagos) is after the due date, part paid included; else unpaid or part paid. Never Void: only
     * VoidInvoice sets that. Dates compare as Y-m-d strings (due_on is a UTC-midnight cast, today is Lagos).
     */
    public static function for(int $paid, int $total, CarbonImmutable $dueOn, CarbonImmutable $today): self
    {
        return match (true) {
            $paid >= $total => self::Paid,
            $today->toDateString() > $dueOn->toDateString() => self::Overdue,
            $paid === 0 => self::Open,
            default => self::PartiallyPaid,
        };
    }

    /**
     * Statuses that still expect money: allocation targets, outstanding sums and overdue candidates.
     *
     * @return list<string>
     */
    public static function unpaidValues(): array
    {
        return [self::Open->value, self::PartiallyPaid->value, self::Overdue->value];
    }

    public function isUnpaid(): bool
    {
        return in_array($this->value, self::unpaidValues(), true);
    }
}
