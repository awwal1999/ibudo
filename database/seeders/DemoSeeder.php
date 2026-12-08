<?php

namespace Database\Seeders;

use App\Models\User;
use App\Modules\Billing\Actions\GenerateInvoices;
use App\Modules\Billing\Actions\ProcessOverdueInvoices;
use App\Modules\Billing\Models\ChargeTemplate;
use App\Modules\Payments\Actions\RecordOfflinePayment;
use App\Modules\Portfolio\Models\Landlord;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Enums\LateFeeType;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Local demo data for clicking through billing, overdue and late fees.
 * Run: php artisan db:seed --class=DemoSeeder (after db:seed). Log in as +2348000000001 / password.
 * Replays every day from the earliest lease start to today so invoices, overdue status,
 * late fees and tenant payment events come out exactly as the daily jobs would make them.
 */
class DemoSeeder extends Seeder
{
    private const PROPERTY = 'Adeola Court (demo)';

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('DemoSeeder only runs in the local and testing environments.');
        }

        $this->call(DatabaseSeeder::class);
        $owner = User::where('phone', '+2348000000001')->firstOrFail();
        $landlord = Landlord::firstOrCreate(
            ['owner_user_id' => $owner->id],
            ['display_name' => 'Test Landlord', 'country' => 'NG', 'currency' => 'NGN', 'invoice_lead_days' => 7],
        );

        if (Property::where('landlord_id', $landlord->id)->where('name', self::PROPERTY)->exists()) {
            $this->command->info('Demo data already exists. Skipping.');

            return;
        }

        $property = Property::factory()->for($landlord)->create(['name' => self::PROPERTY, 'address' => '12 Herbert Macaulay Way, Yaba, Lagos']);
        $units = collect(['Flat 1A', 'Flat 1B', 'Flat 2A', 'Flat 2B'])
            ->map(fn (string $label) => Unit::factory()->for($property)->create(['label' => $label]));

        $today = CarbonImmutable::now('Africa/Lagos')->startOfDay();
        $tenant = fn (string $name, string $phone) => Tenant::factory()->create(['landlord_id' => $landlord->id, 'name' => $name, 'phone' => $phone]);

        // Monthly, 5% late fee after 3 days, repeating: paid early months, then fell behind.
        $behind = $this->lease($units[0], $tenant('Chinedu Okafor', '+2348051110001'), $today->subMonthsNoOverflow(4)->startOfMonth(), LeasePeriod::Monthly, 150_000_00, [
            'late_fee_type' => LateFeeType::Percent, 'late_fee_value' => 500, 'late_fee_grace_days' => 3, 'late_fee_recurring' => true,
        ]);
        ChargeTemplate::newFor($behind, 'Service charge', Money::of(10_000_00, 'NGN'));

        // Monthly, flat N5,000 late fee once: always pays, sometimes late.
        $late = $this->lease($units[1], $tenant('Aisha Bello', '+2348051110002'), $today->subMonthsNoOverflow(3)->startOfMonth(), LeasePeriod::Monthly, 80_000_00, [
            'late_fee_type' => LateFeeType::Flat, 'late_fee_value' => 5_000_00, 'late_fee_grace_days' => 0, 'late_fee_recurring' => false,
        ]);

        // Annual, no late fee, paid on time.
        $good = $this->lease($units[2], $tenant('Tunde Adeyemi', '+2348051110003'), $today->subMonthsNoOverflow(9)->startOfMonth(), LeasePeriod::Annual, 2_400_000_00, []);

        // Flat 2B stays vacant.

        // Payments by date: [lease, months after lease start, day of month, amount in kobo].
        $payments = [
            [$behind, 0, 1, 160_000_00], [$behind, 1, 2, 160_000_00], [$behind, 2, 9, 80_000_00],
            [$late, 0, 1, 80_000_00], [$late, 1, 6, 85_000_00], [$late, 2, 1, 80_000_00],
            [$good, 0, 1, 2_400_000_00],
        ];

        $leases = [$behind, $late, $good];
        $start = min(array_map(fn (Lease $l) => $l->starts_on->toDateString(), $leases));

        for ($day = CarbonImmutable::parse($start, 'Africa/Lagos'); $day->lte($today); $day = $day->addDay()) {
            Carbon::setTestNow($day->setTime(9, 0));

            foreach ($leases as $lease) {
                $lease->refresh();
                app(GenerateInvoices::class)->handle($lease, $day);
                app(ProcessOverdueInvoices::class)->handle($lease, $day);
            }

            foreach ($payments as [$lease, $months, $dom, $amount]) {
                $paidOn = CarbonImmutable::parse($lease->starts_on->toDateString(), 'Africa/Lagos')->addMonthsNoOverflow($months)->setDay($dom);

                if ($paidOn->toDateString() === $day->toDateString()) {
                    app(RecordOfflinePayment::class)->handle($lease->refresh(), Money::of($amount, 'NGN'), $paidOn, 'Bank transfer', null, $owner, (string) Str::uuid());
                }
            }
        }

        Carbon::setTestNow();
        $this->command->info('Demo data created: '.self::PROPERTY.' with 3 leases and 1 vacant unit.');
    }

    /**
     * @param  array<string, mixed>  $lateFee
     */
    private function lease(Unit $unit, Tenant $tenant, CarbonImmutable $startsOn, LeasePeriod $period, int $rent, array $lateFee): Lease
    {
        return Lease::factory()->create([
            'unit_id' => $unit->id,
            'landlord_id' => $unit->landlord_id,
            'tenant_id' => $tenant->id,
            'starts_on' => $startsOn->toDateString(),
            'billing_starts_on' => $startsOn->toDateString(),
            'ends_on' => $startsOn->addYear()->subDay()->toDateString(),
            'period' => $period,
            'rent' => Money::of($rent, 'NGN'),
            'status' => LeaseStatus::Active,
            ...$lateFee,
        ]);
    }
}
