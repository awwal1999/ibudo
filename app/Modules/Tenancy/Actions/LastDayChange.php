<?php

namespace App\Modules\Tenancy\Actions;

use App\Modules\Tenancy\Enums\LeaseStatus;

/**
 * What EndLease changed, read from the locked lease row (dates as Y-m-d, null meaning "no last day").
 */
final readonly class LastDayChange
{
    public function __construct(
        public LeaseStatus $statusBefore,
        public ?string $lastDayBefore,
        public LeaseStatus $statusAfter,
        public ?string $lastDayAfter,
    ) {}

    public function changed(): bool
    {
        return $this->statusBefore !== $this->statusAfter || $this->lastDayBefore !== $this->lastDayAfter;
    }

    /**
     * The audit action: the first last day ends the lease, clearing it undoes the end, anything else changes it.
     */
    public function auditAction(): string
    {
        return match (true) {
            $this->lastDayBefore === null => 'lease.ended',
            $this->lastDayAfter === null => 'lease.end_undone',
            default => 'lease.last_day_changed',
        };
    }
}
