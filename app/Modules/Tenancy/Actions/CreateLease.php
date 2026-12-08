<?php

namespace App\Modules\Tenancy\Actions;

use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Exceptions\LeaseOverlapException;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\BusinessDate;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class CreateLease
{
    public function handle(
        Unit $unit,
        Tenant $tenant,
        CarbonImmutable $startsOn,
        CarbonImmutable $endsOn,
        LeasePeriod $period,
        Money $rent,
    ): Lease {
        if ($unit->landlord_id !== $tenant->landlord_id) {
            throw new InvalidArgumentException('Unit and tenant belong to different landlords.');
        }

        return DB::transaction(function () use ($unit, $tenant, $startsOn, $endsOn, $period, $rent) {
            // Serialize lease creation per unit.
            Unit::query()->whereKey($unit->id)->lockForUpdate()->firstOrFail();

            // End leases the sync job has not yet closed, so renewals can start today.
            Lease::query()
                ->where('unit_id', $unit->id)
                ->whereIn('status', [LeaseStatus::Active->value, LeaseStatus::Upcoming->value])
                ->where('ends_on', '<', BusinessDate::today()->toDateString())
                ->update(['status' => LeaseStatus::Ended->value, 'ended_at' => now()]);

            $overlaps = Lease::query()
                ->where('unit_id', $unit->id)
                ->where('status', '!=', LeaseStatus::Ended->value)
                ->where('starts_on', '<=', $endsOn->toDateString())
                ->where('ends_on', '>=', $startsOn->toDateString())
                ->exists();

            if ($overlaps) {
                throw new LeaseOverlapException;
            }

            $status = LeaseStatus::forDates($startsOn, $endsOn, BusinessDate::today());

            $lease = new Lease([
                'starts_on' => $startsOn,
                'ends_on' => $endsOn,
                'period' => $period,
                'rent' => $rent,
            ]);
            $lease->forceFill([
                'landlord_id' => $unit->landlord_id,
                'unit_id' => $unit->id,
                'tenant_id' => $tenant->id,
                'status' => $status,
            ]);
            if ($status === LeaseStatus::Ended) {
                $lease->forceFill(['ended_at' => now()]);
            }
            $lease->save();

            return $lease;
        });
    }
}
