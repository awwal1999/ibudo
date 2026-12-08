<?php

namespace App\Modules\Tenancy\Actions;

use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Exceptions\LeaseOverlapException;
use App\Modules\Tenancy\Models\Lease;
use App\Support\BusinessDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

final class EndLease
{
    /**
     * Set, change or (with null) clear the tenant's inclusive last day on an active lease. A first last day before
     * today ends the lease now; otherwise it stays active and leases:sync-statuses ends it once today > last day
     * (occupancy follows the status). A changed last day must be today or later. Issued invoices are never touched,
     * including ones past a last day moved earlier (the landlord voids them). Upcoming leases are cancelled instead.
     *
     * Setting the last day it already has is a no-op (the result reports no change).
     *
     * @throws LeaseOverlapException when the new last day runs into the unit's next lease
     */
    public function handle(Lease $lease, ?CarbonImmutable $lastDay): LastDayChange
    {
        $day = $lastDay?->toDateString();

        if ($day !== null && ($day < $lease->starts_on->toDateString() || $day > $lease->ends_on->toDateString())) {
            throw new InvalidArgumentException('The last day must fall within the lease dates.');
        }

        $change = DB::transaction(function () use ($lease, $day): LastDayChange {
            // Same lock order as CreateLease (unit, then lease), so lease creation and last-day changes serialize.
            Unit::query()->whereKey($lease->unit_id)->lockForUpdate()->firstOrFail();
            $locked = Lease::query()->whereKey($lease->id)->lockForUpdate()->firstOrFail();
            $today = BusinessDate::today()->toDateString();

            if ($locked->status === LeaseStatus::Ended) {
                throw new LogicException('This lease has already ended.');
            }

            if ($locked->status === LeaseStatus::Upcoming) {
                throw new LogicException('Cancel an upcoming lease instead of ending it.');
            }

            if ($day === null && $locked->terminated_on === null) {
                throw new LogicException('This lease has no last day to undo.');
            }

            $before = $locked->terminated_on?->toDateString();
            $statusBefore = $locked->status;

            if ($day === $before) {
                return new LastDayChange($statusBefore, $before, $statusBefore, $before);
            }

            if ($day !== null && $before !== null && $day < $today) {
                throw new InvalidArgumentException('A new last day cannot be in the past.');
            }

            $newLastDay = $day ?? $locked->ends_on->toDateString();
            $overlaps = Lease::query()
                ->where('unit_id', $locked->unit_id)
                ->whereKeyNot($locked->id)
                ->where('starts_on', '<=', $newLastDay)
                ->whereRaw('coalesce(terminated_on, ends_on) >= ?', [$locked->starts_on->toDateString()])
                ->whereRaw('coalesce(terminated_on, ends_on) >= starts_on')
                ->exists();

            if ($overlaps) {
                throw new LeaseOverlapException;
            }

            $locked->forceFill(['terminated_on' => $day]);

            if ($day !== null && $day < $today) {
                $locked->forceFill(['status' => LeaseStatus::Ended, 'ended_at' => now()]);
            }

            $locked->save();

            return new LastDayChange($statusBefore, $before, $locked->status, $day);
        });

        $lease->refresh();

        return $change;
    }
}
