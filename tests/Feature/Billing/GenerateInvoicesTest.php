<?php

namespace Tests\Feature\Billing;

use App\Modules\Billing\Accounting\LeaseAccounts;
use App\Modules\Billing\Actions\GenerateInvoices;
use App\Modules\Billing\Actions\IssueInvoice;
use App\Modules\Billing\Data\InvoiceLineData;
use App\Modules\Billing\Enums\InvoiceKind;
use App\Modules\Billing\Enums\InvoiceLineType;
use App\Modules\Billing\Enums\InvoiceStatus;
use App\Modules\Billing\Events\InvoicesIssued;
use App\Modules\Billing\Models\ChargeTemplate;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\InvoiceLine;
use App\Modules\Billing\Schedule\BillingPeriod;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Actions\CreateLease;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use RuntimeException;
use Tests\Concerns\AssertsLedgerInvariants;
use Tests\Concerns\CreatesLandlords;
use Tests\TestCase;

class GenerateInvoicesTest extends TestCase
{
    use AssertsLedgerInvariants, CreatesLandlords, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-15 10:00:00', 'Africa/Lagos'));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function lease(array $attributes = [], int $leadDays = 30): Lease
    {
        $landlord = $this->createLandlord();
        $landlord->forceFill(['invoice_lead_days' => $leadDays])->save();
        $unit = Unit::factory()->for(Property::factory()->for($landlord))->create();

        return Lease::factory()->for($unit)->for(Tenant::factory()->for($landlord))->create($attributes);
    }

    /**
     * @return list<Invoice>
     */
    private function generate(Lease $lease): array
    {
        return app(GenerateInvoices::class)->handle($lease->fresh() ?? $lease);
    }

    public function test_annual_lease_gets_one_rent_invoice_posted_to_the_ledger(): void
    {
        $lease = $this->lease();

        $issued = $this->generate($lease);

        $this->assertCount(1, $issued);
        $invoice = Invoice::query()->with('lines')->firstOrFail();
        $this->assertSame(InvoiceKind::Period, $invoice->kind);
        $this->assertSame(InvoiceStatus::Overdue, $invoice->status);
        $this->assertSame('2027-01-01', $invoice->period_start?->toDateString());
        $this->assertSame('2027-12-31', $invoice->period_end?->toDateString());
        $this->assertSame('2027-01-01', $invoice->due_on->toDateString());
        $this->assertSame(120000000, $invoice->total->amount);
        $this->assertTrue($invoice->paid_amount->isZero());
        $this->assertSame($lease->landlord_id, $invoice->landlord_id);
        $this->assertCount(1, $invoice->lines);
        $this->assertSame(InvoiceLineType::Rent, $invoice->lines[0]->type);
        $this->assertSame(120000000, app(LeaseAccounts::class)->receivableBalance($lease)->amount);
        $journal = Journal::query()->firstOrFail();
        $this->assertSame($invoice->getMorphClass(), $journal->reference_type);
        $this->assertSame($invoice->id, $journal->reference_id);
        $this->assertEveryJournalBalances();
    }

    public function test_generation_is_idempotent(): void
    {
        $lease = $this->lease(['period' => LeasePeriod::Monthly]);

        $first = $this->generate($lease);
        $second = $this->generate($lease);

        $this->assertCount(2, $first);
        $this->assertSame([], $second);
        $this->assertSame(2, Invoice::count());
        $this->assertSame(2, Journal::count());
    }

    public function test_lead_days_decide_how_far_ahead_invoices_are_issued(): void
    {
        $lease = $this->lease(['period' => LeasePeriod::Monthly], leadDays: 30);
        $this->generate($lease);
        $this->assertSame(['2027-01-01', '2027-02-01'], Invoice::query()->orderBy('period_start')->get()->map(fn (Invoice $i) => $i->period_start?->toDateString())->all());

        $this->travelTo(Carbon::parse('2027-01-30 00:15:00', 'Africa/Lagos'));
        $this->generate($lease);
        $this->assertSame(3, Invoice::count());

        $zeroLead = $this->lease(['period' => LeasePeriod::Monthly], leadDays: 0);
        $this->generate($zeroLead);
        $this->assertSame(1, Invoice::where('lease_id', $zeroLead->id)->count());
    }

    public function test_active_dues_templates_are_added_to_each_period_invoice(): void
    {
        $lease = $this->lease(['period' => LeasePeriod::Monthly, 'rent' => Money::of(10000000, 'NGN')], leadDays: 0);
        $dues = ChargeTemplate::newFor($lease, 'Service charge', Money::of(500000, 'NGN'));
        $old = ChargeTemplate::newFor($lease, 'Old levy', Money::of(100, 'NGN'));
        $old->forceFill(['active' => false])->save();

        $this->generate($lease);

        $invoice = Invoice::query()->with('lines')->firstOrFail();
        $this->assertSame(10500000, $invoice->total->amount);
        $this->assertSame([InvoiceLineType::Rent, InvoiceLineType::Dues], $invoice->lines->map(fn ($line) => $line->type)->all());
        $this->assertSame('Service charge', $invoice->lines[1]->name);
        $this->assertSame($dues->id, $invoice->lines[1]->charge_template_id);
        $this->assertEveryJournalBalances();
    }

    public function test_no_invoice_for_a_period_starting_after_the_last_day(): void
    {
        $cut = $this->lease(['period' => LeasePeriod::Monthly, 'terminated_on' => '2027-01-31']);
        $this->generate($cut);
        $this->assertSame(1, Invoice::where('lease_id', $cut->id)->count());

        $later = $this->lease(['period' => LeasePeriod::Monthly, 'terminated_on' => '2027-02-01']);
        $this->generate($later);
        $this->assertSame(2, Invoice::where('lease_id', $later->id)->count());

        $short = $this->lease(['period' => LeasePeriod::Monthly, 'ends_on' => '2027-01-31'], leadDays: 365);
        $this->generate($short);
        $this->assertSame(1, Invoice::where('lease_id', $short->id)->count());
    }

    public function test_billing_start_skips_periods_that_start_before_it(): void
    {
        $lease = $this->lease([
            'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'billing_starts_on' => '2026-06-01',
            'period' => LeasePeriod::Monthly, 'status' => LeaseStatus::Ended,
        ]);

        $this->generate($lease);

        $starts = Invoice::query()->orderBy('period_start')->get()->map(fn (Invoice $i) => $i->period_start?->toDateString())->all();
        $this->assertCount(7, $starts);
        $this->assertSame('2026-06-01', $starts[0]);
    }

    public function test_creating_a_lease_issues_due_invoices_immediately(): void
    {
        $landlord = $this->createLandlord();
        $unitA = Unit::factory()->for(Property::factory()->for($landlord))->create();
        $unitB = Unit::factory()->for(Property::factory()->for($landlord))->create();
        $unitC = Unit::factory()->for(Property::factory()->for($landlord))->create();
        $tenant = Tenant::factory()->for($landlord)->create();
        $payload = fn (Unit $unit, array $extra = []) => array_merge([
            'unit_id' => $unit->id, 'tenant_id' => $tenant->id, 'starts_on' => '2026-11-01',
            'ends_on' => '2027-10-31', 'period' => 'monthly', 'rent' => '100,000',
        ], $extra);

        $this->actingAs($landlord->owner)->post(route('leases.store'), $payload($unitA, ['billing_start' => 'lease_start']))->assertSessionHasNoErrors();
        $this->actingAs($landlord->owner)->post(route('leases.store'), $payload($unitB, ['billing_start' => 'next_period']))->assertSessionHasNoErrors();
        $this->actingAs($landlord->owner)->post(route('leases.store'), $payload($unitC, ['billing_start' => 'current_period']))->assertSessionHasNoErrors();
        $this->actingAs($landlord->owner)->post(route('leases.store'), $payload($unitC))->assertSessionHasErrors('billing_start');

        $leaseA = Lease::where('unit_id', $unitA->id)->firstOrFail();
        $leaseB = Lease::where('unit_id', $unitB->id)->firstOrFail();
        $this->assertSame(4, Invoice::where('lease_id', $leaseA->id)->count());
        $this->assertSame(
            ['2027-02-01'],
            Invoice::where('lease_id', $leaseB->id)->orderBy('period_start')->get()->map(fn (Invoice $i) => $i->period_start?->toDateString())->all(),
        );
        // current_period: the period containing today is billed (due on its start, already past).
        $leaseC = Lease::where('unit_id', $unitC->id)->firstOrFail();
        $this->assertSame(
            ['2027-01-01', '2027-02-01'],
            Invoice::where('lease_id', $leaseC->id)->orderBy('period_start')->get()->map(fn (Invoice $i) => $i->period_start?->toDateString())->all(),
        );
    }

    public function test_a_billing_failure_rolls_back_the_new_lease(): void
    {
        $landlord = $this->createLandlord();
        $unit = Unit::factory()->for(Property::factory()->for($landlord))->create();
        $tenant = Tenant::factory()->for($landlord)->create();
        // Fails after the listener has issued invoices and posted journals, inside the lease-creation transaction.
        Event::listen(InvoicesIssued::class, fn () => throw new RuntimeException('Billing failed.'));

        try {
            app(CreateLease::class)->handle(
                $unit, $tenant, CarbonImmutable::parse('2027-01-01'), CarbonImmutable::parse('2027-12-31'),
                LeasePeriod::Monthly, Money::of(10000000, 'NGN'),
            );
            $this->fail('Lease creation should have failed.');
        } catch (RuntimeException $e) {
            $this->assertSame('Billing failed.', $e->getMessage());
        }

        $this->assertSame(0, Lease::count());
        $this->assertSame(0, Invoice::count());
        $this->assertSame(0, InvoiceLine::count());
        $this->assertSame(0, Journal::count());
    }

    public function test_invoices_issued_fires_once_per_run_that_issued_something(): void
    {
        Event::fake([InvoicesIssued::class]);
        $lease = $this->lease(['period' => LeasePeriod::Monthly]);

        $this->generate($lease);
        $this->generate($lease);

        Event::assertDispatchedTimes(InvoicesIssued::class, 1);
        Event::assertDispatched(InvoicesIssued::class, fn (InvoicesIssued $event) => $event->leaseId === $lease->id);
    }

    public function test_database_allows_one_invoice_per_lease_period(): void
    {
        $lease = $this->lease();
        $this->generate($lease);

        $this->expectException(QueryException::class);

        app(IssueInvoice::class)->handle(
            $lease,
            InvoiceKind::Period,
            new BillingPeriod(CarbonImmutable::parse('2027-01-01'), CarbonImmutable::parse('2027-12-31')),
            CarbonImmutable::parse('2027-01-01'),
            [new InvoiceLineData(InvoiceLineType::Rent, 'Rent', Money::of(1, 'NGN'))],
        );
    }

    public function test_command_generates_for_active_and_upcoming_leases_only(): void
    {
        $active = $this->lease();
        $upcoming = $this->lease(['starts_on' => '2027-02-01', 'ends_on' => '2028-01-31', 'status' => LeaseStatus::Upcoming]);
        $ended = $this->lease(['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'status' => LeaseStatus::Ended]);

        $this->artisan('invoices:generate')->assertSuccessful();

        $this->assertSame(1, Invoice::where('lease_id', $active->id)->count());
        $this->assertSame(1, Invoice::where('lease_id', $upcoming->id)->count());
        $this->assertSame(0, Invoice::where('lease_id', $ended->id)->count());
    }

    public function test_command_isolates_a_failing_lease_and_exits_with_failure(): void
    {
        Exceptions::fake();
        $first = $this->lease();
        $failing = $this->lease();
        $last = $this->lease();
        Invoice::creating(function (Invoice $invoice) use ($failing): void {
            if ($invoice->lease_id === $failing->id) {
                throw new RuntimeException('Generation failed.');
            }
        });

        $this->artisan('invoices:generate')
            ->expectsOutput("Lease {$failing->id}: Generation failed.")
            ->expectsOutput('Issued 2 invoice(s); 1 lease(s) failed.')
            ->assertFailed();

        $this->assertSame(1, Invoice::where('lease_id', $first->id)->count());
        $this->assertSame(0, Invoice::where('lease_id', $failing->id)->count());
        $this->assertSame(1, Invoice::where('lease_id', $last->id)->count());
        $this->assertLeaseLedgerMatchesInvoices($failing);
        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'Generation failed.');
    }

    public function test_command_bills_a_lease_with_a_future_last_day_until_it_ends(): void
    {
        $lease = $this->lease(['period' => LeasePeriod::Monthly, 'terminated_on' => '2027-03-01'], leadDays: 30);

        $this->artisan('invoices:generate')->assertSuccessful();
        $this->assertSame(2, Invoice::where('lease_id', $lease->id)->count());

        // Mar 1 is the last day, so the March period is billed (inclusive), and nothing after it.
        $this->travelTo(Carbon::parse('2027-02-20 00:10:00', 'Africa/Lagos'));
        $this->artisan('invoices:generate')->assertSuccessful();
        $this->assertSame(3, Invoice::where('lease_id', $lease->id)->count());

        $this->travelTo(Carbon::parse('2027-03-02 00:05:00', 'Africa/Lagos'));
        $this->artisan('leases:sync-statuses')->assertSuccessful();
        $this->assertSame(LeaseStatus::Ended, $lease->fresh()?->status);
        $this->artisan('invoices:generate')->assertSuccessful();
        $this->assertSame(3, Invoice::where('lease_id', $lease->id)->count());
    }

    public function test_command_is_scheduled_after_the_status_sync(): void
    {
        $events = collect(app(Schedule::class)->events());
        $generate = $events->first(fn ($e) => str_contains((string) $e->command, 'invoices:generate'));
        $sync = $events->first(fn ($e) => str_contains((string) $e->command, 'leases:sync-statuses'));

        $this->assertNotNull($generate);
        $this->assertNotNull($sync);
        $this->assertSame('10 0 * * *', $generate->expression);
        $this->assertSame('5 0 * * *', $sync->expression);
        $this->assertSame('Africa/Lagos', $generate->timezone);
        $this->assertSame('Africa/Lagos', $sync->timezone);
    }
}
