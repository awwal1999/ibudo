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

        DB::statement('UPDATE leases SET billing_starts_on = starts_on');

        // Leases ended early before this column existed: their last day is the (Lagos) day they were ended; ended
        // before they started means cancelled (zero-length marker starts_on - 1).
        DB::statement(<<<'SQL'
            UPDATE leases
            SET terminated_on = CASE
                WHEN ((ended_at AT TIME ZONE 'UTC') AT TIME ZONE 'Africa/Lagos')::date < starts_on THEN starts_on - 1
                ELSE ((ended_at AT TIME ZONE 'UTC') AT TIME ZONE 'Africa/Lagos')::date
            END
            WHERE status = 'ended'
              AND ended_at IS NOT NULL
              AND ((ended_at AT TIME ZONE 'UTC') AT TIME ZONE 'Africa/Lagos')::date < ends_on
            SQL);

        // Active leases bill from the next period start after today: rent is due in advance, so the current
        // period is already due and usually paid outside Ibudo.
        $today = CarbonImmutable::now((string) config('ibudo.timezone'))->toDateString();

        DB::table('leases')->where('status', 'active')->orderBy('id')->each(function (stdClass $lease) use ($today): void {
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
