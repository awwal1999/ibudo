<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Frozen copy of LeasePeriod::months() as of this migration. */
    private const MONTHS = ['annual' => 12, 'biannual' => 6, 'quarterly' => 3, 'monthly' => 1];

    public function up(): void
    {
        Schema::table('leases', function (Blueprint $table) {
            $table->date('terminated_on')->nullable();
            $table->date('billing_starts_on')->nullable();
        });

        // The business timezone, read once so the SQL and PHP parts agree on what "today" and "the day ended" mean.
        $timezone = (string) config('ibudo.timezone');
        $today = CarbonImmutable::now($timezone)->toDateString();

        DB::statement('UPDATE leases SET billing_starts_on = starts_on');

        // Leases ended early before this column existed. Ending on day D meant the unit was vacant from D (a new
        // lease could start that day), so the tenant's last day is D - 1. If that falls before the start, the lease
        // never ran: cancelled, zero-length marker starts_on - 1. Leases that ended naturally keep a null last day.
        DB::update(<<<'SQL'
            UPDATE leases
            SET terminated_on = GREATEST(
                ((ended_at AT TIME ZONE 'UTC') AT TIME ZONE ?)::date - 1,
                starts_on - 1
            )
            WHERE status = 'ended'
              AND ended_at IS NOT NULL
              AND ((ended_at AT TIME ZONE 'UTC') AT TIME ZONE ?)::date - 1 < ends_on
            SQL, [$timezone, $timezone]);

        // Running leases bill from the next period start after today: rent is due in advance, so the current
        // period is already due and usually paid outside Ibudo. Upcoming leases the sync job has not activated yet
        // although they already started count as running.
        DB::table('leases')
            ->where(fn ($query) => $query->where('status', 'active')
                ->orWhere(fn ($query) => $query->where('status', 'upcoming')->where('starts_on', '<=', $today)))
            ->orderBy('id')
            ->each(function (stdClass $lease) use ($today): void {
                $startsOn = CarbonImmutable::parse((string) $lease->starts_on);
                $step = self::MONTHS[(string) $lease->period] ?? 12;
                $next = $startsOn;

                for ($k = 1; $k <= 1200 && $next->toDateString() <= $today; $k++) {
                    $next = $startsOn->addMonthsNoOverflow($k * $step);
                }

                DB::table('leases')->where('id', $lease->id)->update(['billing_starts_on' => $next->toDateString()]);
            });

        DB::statement('ALTER TABLE leases ALTER COLUMN billing_starts_on SET NOT NULL');
        DB::statement('ALTER TABLE leases ADD CONSTRAINT leases_terminated_on_within_term CHECK (terminated_on IS NULL OR (terminated_on >= starts_on - 1 AND terminated_on <= ends_on))');
        DB::statement('ALTER TABLE leases ADD CONSTRAINT leases_billing_starts_on_check CHECK (billing_starts_on >= starts_on)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE leases DROP CONSTRAINT IF EXISTS leases_billing_starts_on_check');
        DB::statement('ALTER TABLE leases DROP CONSTRAINT IF EXISTS leases_terminated_on_within_term');

        Schema::table('leases', function (Blueprint $table) {
            $table->dropColumn(['terminated_on', 'billing_starts_on']);
        });
    }
};
