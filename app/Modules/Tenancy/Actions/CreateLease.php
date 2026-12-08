<?php

namespace App\Modules\Tenancy\Actions;

use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Data\LateFeeSettings;
use App\Modules\Tenancy\Enums\BillingStart;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Events\LeaseCreated;
use App\Modules\Tenancy\Exceptions\BillingStartNotAllowedException;
use App\Modules\Tenancy\Exceptions\LeaseOverlapException;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\BusinessDate;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

final class CreateLease
{
    /**
     * @param  BillingStart  $billingStart  LeaseStart bills every period; CurrentPeriod starts at the period containing
     *                                      today; NextPeriod (tenant paid the current period) at the first start after
     *                                      today. Upcoming leases only allow LeaseStart.
     *                                      The chosen start may fall after ends_on (tenant already paid the last
     *                                      period): the lease is then never billed.
     * @param  LateFeeSettings|null  $lateFee  Off when null (pending Margaret, decision 2).
     *
     * @throws BillingStartNotAllowedException when an upcoming lease picks anything but LeaseStart
     */
    public function handle(
        Unit $unit,
        Tenant $tenant,
        CarbonImmutable $startsOn,
        CarbonImmutable $endsOn,
        LeasePeriod $period,
        Money $rent,
        BillingStart $billingStart = BillingStart::LeaseStart,
        ?LateFeeSettings $lateFee = null,
    ): Lease {
        if ($unit->landlord_id !== $tenant->landlord_id) {
            throw new InvalidArgumentException('Unit and tenant belong to different landlords.');
        }

        return DB::transaction(function () use ($unit, $tenant, $startsOn, $endsOn, $period, $rent, $billingStart, $lateFee) {
            // Serialize lease creation per unit.
            Unit::query()->whereKey($unit->id)->lockForUpdate()->firstOrFail();

            $today = BusinessDate::today();

            // End leases the sync job has not yet closed, so renewals can start today.
            Lease::query()
                ->where('unit_id', $unit->id)
                ->whereIn('status', [LeaseStatus::Active->value, LeaseStatus::Upcoming->value])
                ->whereRaw('coalesce(terminated_on, ends_on) < ?', [$today->toDateString()])
                ->update(['status' => LeaseStatus::Ended->value, 'ended_at' => now()]);

            // Every lease (ended ones too) occupies the unit from starts_on to its inclusive last day; cancelled
            // (zero-length, last day before start) leases occupy nothing.
            $overlaps = Lease::query()
                ->where('unit_id', $unit->id)
                ->where('starts_on', '<=', $endsOn->toDateString())
                ->whereRaw('coalesce(terminated_on, ends_on) >= ?', [$startsOn->toDateString()])
                ->whereRaw('coalesce(terminated_on, ends_on) >= starts_on')
                ->exists();

            if ($overlaps) {
                throw new LeaseOverlapException;
            }

            $status = LeaseStatus::forDates($startsOn, $endsOn, $today);
            if ($billingStart !== BillingStart::LeaseStart && $startsOn->toDateString() > $today->toDateString()) {
                throw new BillingStartNotAllowedException;
            }

            $billingStartsOn = match ($billingStart) {
                BillingStart::LeaseStart => $startsOn,
                BillingStart::CurrentPeriod => $period->currentStart($startsOn, $today),
                BillingStart::NextPeriod => $period->firstStartAfter($startsOn, $today),
            };

            if (! $period->isPeriodStart($startsOn, $billingStartsOn)) {
                throw new LogicException('Billing must start on a period boundary.');
            }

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
                'billing_starts_on' => $billingStartsOn,
                ...($lateFee ?? LateFeeSettings::none())->toAttributes(),
            ]);
            if ($status === LeaseStatus::Ended) {
                $lease->forceFill(['ended_at' => now()]);
            }
            $lease->save();

            LeaseCreated::dispatch($lease);

            return $lease;
        });
    }
}
