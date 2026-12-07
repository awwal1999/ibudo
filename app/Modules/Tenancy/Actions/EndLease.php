<?php

namespace App\Modules\Tenancy\Actions;

use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Models\Lease;
use LogicException;

final class EndLease
{
    public function handle(Lease $lease): void
    {
        if ($lease->status === LeaseStatus::Ended) {
            throw new LogicException('This lease has already ended.');
        }

        $lease->forceFill(['status' => LeaseStatus::Ended, 'ended_at' => now()])->save();
    }
}
