<?php

namespace Tests\Feature\Payments;

use App\Models\User;
use App\Modules\Billing\Accounting\LeaseAccounts;
use App\Modules\Billing\Actions\CreateOneOffCharge;
use App\Modules\Billing\Actions\GenerateInvoices;
use App\Modules\Billing\Actions\VoidInvoice;
use App\Modules\Billing\Models\ChargeTemplate;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Payments\Actions\RecordOfflinePayment;
use App\Modules\Payments\Actions\ReversePayment;
use App\Modules\Payments\Models\Payment;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Actions\EndLease;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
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
     * @return array<string, array{int}>
     */
    public static function seeds(): array
    {
        return ['seed 20261209' => [20261209], 'seed 7' => [7], 'seed 424242' => [424242]];
    }

    /**
     * If a coverage count at the end fails for a seed, change the seed. Never weaken the invariant assertions.
     */
    #[DataProvider('seeds')]
    public function test_random_operations_keep_the_ledger_and_invoices_consistent(int $seed): void
    {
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
        $reversals = 0;
        $keys = [];

        // 240 days so a last day can pass and the daily sync ends the lease mid-run (seed 7 does).
        for ($day = 0; $day < 240; $day++) {
            $today = $start->addDays($day);
            $this->travelTo($today);
            $date = CarbonImmutable::parse($today->toDateString());

            // The daily jobs, in production order: statuses at 00:05, then invoices.
            Artisan::call('leases:sync-statuses');
            app(GenerateInvoices::class)->handle($lease);

            $roll = $this->rng->getInt(1, 12);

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
            }

            $this->assertLeaseLedgerMatchesInvoices($lease);
        }

        $this->assertGreaterThan(4, Invoice::query()->where('kind', 'period')->count());
        $this->assertGreaterThan(4, Payment::count());
        $this->assertGreaterThan(0, $reversals);

        // Unwind everything: reverse every payment, then void every invoice (now all unpaid). The receivable
        // must return to exactly zero and every invariant must still hold.
        foreach (Payment::query()->where('status', 'succeeded')->orderBy('id')->get() as $payment) {
            app(ReversePayment::class)->handle($payment, 'Unwind', $owner);
        }
        foreach (Invoice::query()->where('status', '!=', 'void')->orderBy('id')->get() as $invoice) {
            app(VoidInvoice::class)->handle($invoice, $owner);
        }

        $this->assertTrue(app(LeaseAccounts::class)->receivableBalance($lease)->isZero());
        $this->assertLeaseLedgerMatchesInvoices($lease);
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
}
