<?php

namespace App\Modules\Tenancy\Actions;

use App\Modules\Tenancy\Data\LateFeeSettings;
use App\Modules\Tenancy\Models\Lease;
use App\Support\LeaseCancelledException;
use Illuminate\Support\Facades\DB;

/**
 * Change a lease's late-fee settings. Forward only: fees already on invoices never change; the daily overdue job
 * reads the new settings on its next run.
 */
final class UpdateLateFee
{
    /**
     * @return array{LateFeeSettings, LateFeeSettings} the settings before and after
     */
    public function handle(Lease $lease, LateFeeSettings $settings): array
    {
        return DB::transaction(function () use ($lease, $settings): array {
            // The lease lock the overdue job takes, so a run never reads half-saved settings.
            $locked = Lease::query()->whereKey($lease->id)->lockForUpdate()->firstOrFail();

            if ($locked->isCancelled()) {
                throw new LeaseCancelledException;
            }

            $before = $locked->lateFee();

            if (! $before->equals($settings)) {
                $locked->forceFill($settings->toAttributes())->save();
            }

            $lease->refresh();

            return [$before, $settings];
        });
    }
}
