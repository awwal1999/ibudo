<?php

namespace App\Modules\Tenancy\Actions;

use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Models\Lease;
use LogicException;

final class EndLease
{
    public function handle(Lease $lease): void
    {
        $updated = Lease::query()->whereKey($lease->id)->where('status', '!=', LeaseStatus::Ended->value)
            ->update(['status' => LeaseStatus::Ended->value, 'ended_at' => now()]);

        if ($updated === 0) {
            throw new LogicException('This lease has already ended.');
        }

        $lease->refresh();
    }
}
