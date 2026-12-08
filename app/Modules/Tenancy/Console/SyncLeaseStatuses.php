<?php

namespace App\Modules\Tenancy\Console;

use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Models\Lease;
use App\Support\BusinessDate;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;

class SyncLeaseStatuses extends Command
{
    protected $signature = 'leases:sync-statuses';

    protected $description = 'End expired leases and activate leases whose start date has arrived';

    public function handle(): int
    {
        $today = BusinessDate::today()->toDateString();

        $ended = Lease::query()
            ->whereIn('status', [LeaseStatus::Active->value, LeaseStatus::Upcoming->value])
            ->whereRaw('coalesce(terminated_on, ends_on) < ?', [$today])
            ->update(['status' => LeaseStatus::Ended->value, 'ended_at' => now()]);

        $activated = 0;

        Lease::query()
            ->where('status', LeaseStatus::Upcoming->value)
            ->where('starts_on', '<=', $today)
            ->orderBy('id')
            ->each(function (Lease $lease) use (&$activated) {
                try {
                    $lease->forceFill(['status' => LeaseStatus::Active])->save();
                    $activated++;
                } catch (UniqueConstraintViolationException) {
                    $this->warn("Lease {$lease->id} not activated: unit {$lease->unit_id} already has an active lease.");
                }
            });

        $this->info("Ended {$ended} lease(s), activated {$activated} lease(s).");

        return self::SUCCESS;
    }
}
