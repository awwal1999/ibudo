<?php

namespace Tests\Feature\Payments;

use App\Models\User;
use App\Modules\Billing\Accounting\LeaseAccounts;
use App\Modules\Billing\Actions\CreateOneOffCharge;
use App\Modules\Billing\Actions\GenerateInvoices;
use App\Modules\Billing\Actions\VoidInvoice;
use App\Modules\Billing\Actions\WaiveLateFee;
use App\Modules\Billing\Models\ChargeTemplate;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\InvoiceLine;
use App\Modules\Payments\Actions\RecordOfflinePayment;
use App\Modules\Payments\Actions\ReversePayment;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\TenantPaymentEvent;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Actions\EndLease;
use App\Modules\Tenancy\Actions\UpdateLateFee;
use App\Modules\Tenancy\Data\LateFeeSettings;
use App\Modules\Tenancy\Enums\LateFeeType;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Concerns\AssertsLedgerInvariants;
use Tests\Concerns\CreatesLandlords;
use Tests\TestCase;

class LedgerInvariantTest extends TestCase
{
    use AssertsLedgerInvariants, CreatesLandlords, RefreshDatabase;

    /** Own seeded generator: the global mt_rand stream is shared with factories, so it varies with test order. */
    private Randomizer $rng;

    /**
     * The second value says whether the lease must end mid-run for that seed (the daily sync ends it once its
     * last day passes), so the arrears-after-end scenario cannot silently drop out of the suite.
     *
     * @return array<string, array{int, bool}>
     */
    public static function seeds(): array
    {
        return ['seed 20261209' => [20261209, true], 'seed 8' => [8, true], 'seed 424242' => [424242, false]];
    }

    /**
     * If a coverage count at the end fails for a seed, change the seed. Never weaken the invariant assertions.
     * Seeds 20261209 and 8 end the lease mid-run (asserted below); 424242 runs to the end of the loop active.
     */
    #[DataProvider('seeds')]
    public function test_random_operations_keep_the_ledger_and_invoices_consistent(int $seed, bool $leaseEnds): void
    {
        Exceptions::fake();
        $this->rng = new Randomizer(new Mt19937($seed));
        $start = CarbonImmutable::parse('2027-01-01 09:00:00', 'Africa/Lagos');
        $this->travelTo($start);

        $landlord = $this->createLandlord();
        $landlord->forceFill(['invoice_lead_days' => 7])->save();
        $owner = $landlord->owner;
        $lease = Lease::factory()->for(Unit::factory()->for(Property::factory()->for($landlord)))->create([
            'starts_on' => '2027-01-01',
            'ends_on' => '2027-12-31',
            'period' => LeasePeriod::Monthly,
            'rent' => Money::of(10_000_000, 'NGN'),
        ]);
        ChargeTemplate::newFor($lease, 'Service', Money::of(750_000, 'NGN'));
        // A recurring fee from day one so late fees and waivers happen often; changed at random below.
        app(UpdateLateFee::class)->handle($lease, new LateFeeSettings(LateFeeType::Flat, 500_000, 3, true));
        $reversals = 0;
        $waivers = 0;
        $settingsChanges = 0;
        $keys = [];

        // 240 days so a last day can pass and the daily sync ends the lease mid-run; arrears keep accruing after.
        for ($day = 0; $day < 240; $day++) {
            $today = $start->addDays($day);
            $this->travelTo($today);
            $date = CarbonImmutable::parse($today->toDateString());

            // The daily jobs, in production order: statuses 00:05, invoices 00:10, overdue and late fees 00:15.
            // A job swallows per-lease failures (report + exit 1), so assert the exit code to see them here.
            $this->assertSame(0, Artisan::call('leases:sync-statuses'), Artisan::output());
            app(GenerateInvoices::class)->handle($lease);
            $this->assertSame(0, Artisan::call('invoices:mark-overdue'), Artisan::output());

            $roll = $this->rng->getInt(1, 14);

            if ($roll <= 2) {
                // One in four submissions replays an earlier form (double click / retry): no second write.
                $replay = $keys !== [] && $this->rng->getInt(1, 4) === 1;
                $key = $replay ? $keys[$this->rng->getInt(0, count($keys) - 1)] : (string) Str::uuid();
                $before = Payment::count();
                app(RecordOfflinePayment::class)->handle(
                    $lease,
                    Money::of($this->rng->getInt(1, 1_200) * 10_000, 'NGN'),
                    $date->subDays($this->rng->getInt(0, 20)),
                    null,
                    null,
                    $owner,
                    $key,
                );
                $this->assertSame($replay ? $before : $before + 1, Payment::count());
                $keys[] = $key;
            } elseif ($roll === 3) {
                $reversals += $this->reverseRandomPayment($owner);
            } elseif ($roll === 4) {
                app(CreateOneOffCharge::class)->handle($lease, 'Repair', Money::of($this->rng->getInt(1, 500) * 10_000, 'NGN'), $date->addDays($this->rng->getInt(0, 30)));
            } elseif ($roll === 5) {
                $this->voidRandomUnpaidInvoice($owner);
            } elseif ($roll === 6) {
                // Set or move the last day (today or later) while still active; once the sync has ended the lease
                // it is final. Billing follows the last day from the next generation.
                $lastDay = $date->addDays($this->rng->getInt(0, 200));
                $endsOn = $lease->ends_on->toDateString();
                $current = $lease->fresh() ?? $lease;

                if ($current->status === LeaseStatus::Active) {
                    app(EndLease::class)->handle($current, $lastDay->toDateString() > $endsOn ? CarbonImmutable::parse($endsOn) : $lastDay);
                }
            } elseif ($roll === 7) {
                app(UpdateLateFee::class)->handle($lease, $this->randomLateFee());
                $settingsChanges++;
            } elseif ($roll === 8) {
                $waivers += $this->waiveRandomLateFee($owner);
            }

            $this->assertLeaseLedgerMatchesInvoices($lease);
        }

        $this->assertGreaterThan(4, Invoice::query()->where('kind', 'period')->count());
        $this->assertGreaterThan(4, Payment::count());
        $this->assertGreaterThan(0, $reversals);
        $this->assertGreaterThan(0, $settingsChanges);
        $this->assertGreaterThan(0, InvoiceLine::query()->where('type', 'late_fee')->count());
        $this->assertGreaterThan(0, $waivers);
        $this->assertGreaterThan(0, TenantPaymentEvent::query()->where('kind', 'overdue')->count());
        $this->assertSame($leaseEnds, $lease->fresh()->status === LeaseStatus::Ended);

        // Unwind everything: reverse every payment, then void every invoice (now all unpaid). The receivable
        // must return to exactly zero, no payment event may stay live, and every invariant must still hold.
        foreach (Payment::query()->where('status', 'succeeded')->orderBy('id')->get() as $payment) {
            app(ReversePayment::class)->handle($payment, 'Unwind', $owner);
        }
        foreach (Invoice::query()->where('status', '!=', 'void')->orderBy('id')->get() as $invoice) {
            app(VoidInvoice::class)->handle($invoice, $owner);
        }

        $this->assertTrue(app(LeaseAccounts::class)->receivableBalance($lease)->isZero());
        $this->assertSame(0, TenantPaymentEvent::query()->whereNotNull('payment_id')->whereNull('reversed_at')->count());
        $this->assertLeaseLedgerMatchesInvoices($lease);
        Exceptions::assertNothingReported();
    }

    private function reverseRandomPayment(User $owner): int
    {
        $payments = Payment::query()->where('status', 'succeeded')->orderBy('id')->get();

        if ($payments->isEmpty()) {
            return 0;
        }

        app(ReversePayment::class)->handle($payments[$this->rng->getInt(0, $payments->count() - 1)], 'Scenario', $owner);

        return 1;
    }

    private function voidRandomUnpaidInvoice(User $owner): void
    {
        $invoices = Invoice::query()->whereIn('status', ['open', 'overdue'])->where('paid_amount', 0)->orderBy('id')->get();

        if ($invoices->isNotEmpty()) {
            app(VoidInvoice::class)->handle($invoices[$this->rng->getInt(0, $invoices->count() - 1)], $owner);
        }
    }

    private function randomLateFee(): LateFeeSettings
    {
        $grace = $this->rng->getInt(0, 10);
        $recurring = $this->rng->getInt(0, 1) === 1;

        return match ($this->rng->getInt(0, 2)) {
            0 => LateFeeSettings::none(),
            1 => new LateFeeSettings(LateFeeType::Flat, $this->rng->getInt(1, 1_000) * 1_000, $grace, $recurring),
            default => new LateFeeSettings(LateFeeType::Percent, $this->rng->getInt(1, 2_000), $grace, $recurring),
        };
    }

    private function waiveRandomLateFee(User $owner): int
    {
        $lines = InvoiceLine::query()
            ->select('invoice_lines.*')
            ->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')
            ->where('invoice_lines.type', 'late_fee')
            ->whereNull('invoice_lines.waived_at')
            ->where('invoice_lines.paid_amount', 0)
            ->where('invoices.status', '!=', 'void')
            ->orderBy('invoice_lines.id')
            ->get();

        if ($lines->isEmpty()) {
            return 0;
        }

        app(WaiveLateFee::class)->handle($lines[$this->rng->getInt(0, $lines->count() - 1)], $owner);

        return 1;
    }
}
