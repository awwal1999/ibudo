<?php

namespace Tests\Feature\Payments;

use App\Modules\Billing\Actions\GenerateInvoices;
use App\Modules\Billing\Actions\ProcessOverdueInvoices;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Payments\Actions\RecordOfflinePayment;
use App\Modules\Payments\Actions\ReversePayment;
use App\Modules\Payments\Enums\PaymentEventKind;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\TenantPaymentEvent;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\Concerns\AssertsLedgerInvariants;
use Tests\Concerns\CreatesLandlords;
use Tests\TestCase;

class PaymentEventsTest extends TestCase
{
    use AssertsLedgerInvariants, CreatesLandlords, RefreshDatabase;

    private Lease $lease;

    private Invoice $january;

    private Invoice $february;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-15 10:00:00', 'Africa/Lagos'));
        $landlord = $this->createLandlord();
        $landlord->forceFill(['invoice_lead_days' => 30])->save();
        $this->lease = Lease::factory()
            ->for(Unit::factory()->for(Property::factory()->for($landlord)))
            ->for(Tenant::factory()->for($landlord))
            ->create(['period' => LeasePeriod::Monthly, 'rent' => Money::of(10_000_000, 'NGN')]);
        app(GenerateInvoices::class)->handle($this->lease);
        [$this->january, $this->february] = Invoice::query()->orderBy('due_on')->get()->all();
    }

    private function pay(int $amount, string $paidOn): Payment
    {
        return app(RecordOfflinePayment::class)->handle($this->lease, Money::of($amount, 'NGN'), CarbonImmutable::parse($paidOn), null, null, $this->lease->tenant->landlord->owner);
    }

    /**
     * @return list<array{string, int, int, int|null}> kind, invoice id, amount, days late
     */
    private function events(): array
    {
        return TenantPaymentEvent::query()
            ->whereNull('reversed_at')
            ->orderBy('id')
            ->get()
            ->map(fn (TenantPaymentEvent $event) => [$event->kind->value, $event->invoice_id, $event->amount->amount, $event->days_late])
            ->all();
    }

    public function test_a_payment_after_the_due_date_that_settles_the_invoice_is_late(): void
    {
        $payment = $this->pay(10_000_000, '2027-01-10');

        $this->assertSame([['late', $this->january->id, 10_000_000, 9]], $this->events());
        $event = TenantPaymentEvent::query()->firstOrFail();
        $this->assertSame($payment->id, $event->payment_id);
        $this->assertSame($this->lease->tenant_id, $event->tenant_id);
        $this->assertSame($this->lease->landlord_id, $event->landlord_id);
        $this->assertSame('2027-01-10', $event->occurred_on->toDateString());
        $this->assertLeaseLedgerMatchesInvoices($this->lease);
    }

    public function test_a_payment_on_or_before_the_due_date_is_on_time(): void
    {
        $this->pay(20_000_000, '2027-01-15');

        $this->assertSame([
            ['late', $this->january->id, 10_000_000, 14],
            ['on_time', $this->february->id, 10_000_000, 0],
        ], $this->events());
    }

    public function test_a_share_that_leaves_the_invoice_unpaid_is_partial(): void
    {
        $this->pay(4_000_000, '2027-01-05');
        $this->pay(6_000_000, '2027-01-12');

        $this->assertSame([
            ['partial', $this->january->id, 4_000_000, 4],
            ['late', $this->january->id, 6_000_000, 11],
        ], $this->events());
        $this->assertLeaseLedgerMatchesInvoices($this->lease);
    }

    public function test_the_overdue_job_records_one_overdue_event_per_invoice(): void
    {
        $this->pay(4_000_000, '2027-01-05');

        app(ProcessOverdueInvoices::class)->handle($this->lease);
        app(ProcessOverdueInvoices::class)->handle($this->lease);

        $overdue = TenantPaymentEvent::query()->where('kind', PaymentEventKind::Overdue->value)->get();
        $this->assertCount(1, $overdue);
        $this->assertSame($this->january->id, $overdue[0]->invoice_id);
        $this->assertNull($overdue[0]->payment_id);
        $this->assertSame(6_000_000, $overdue[0]->amount->amount);
        $this->assertSame(14, $overdue[0]->days_late);
        $this->assertSame('2027-01-15', $overdue[0]->occurred_on->toDateString());
    }

    public function test_reversing_a_payment_marks_its_events_and_records_overdue(): void
    {
        $payment = $this->pay(10_000_000, '2027-01-10');

        app(ReversePayment::class)->handle($payment, 'Bounced', $this->lease->tenant->landlord->owner);
        app(ProcessOverdueInvoices::class)->handle($this->lease);

        $this->assertNotNull(TenantPaymentEvent::query()->where('payment_id', $payment->id)->firstOrFail()->reversed_at);
        $this->assertSame([['overdue', $this->january->id, 10_000_000, 14]], $this->events());
        $this->assertSame(1, TenantPaymentEvent::query()->where('kind', 'overdue')->count());
        $this->assertLeaseLedgerMatchesInvoices($this->lease);
    }

    public function test_an_on_time_payment_recorded_late_clears_the_overdue_event(): void
    {
        app(ProcessOverdueInvoices::class)->handle($this->lease);
        $this->assertSame([['overdue', $this->january->id, 10_000_000, 14]], $this->events());

        // The tenant paid on Jan 1; the landlord records it on Jan 15.
        $this->pay(10_000_000, '2027-01-01');

        $this->assertSame([['on_time', $this->january->id, 10_000_000, 0]], $this->events());
        $this->assertNotNull(TenantPaymentEvent::query()->where('kind', 'overdue')->firstOrFail()->reversed_at);
        $this->assertLeaseLedgerMatchesInvoices($this->lease);
    }

    public function test_a_payment_on_the_due_date_is_on_time(): void
    {
        $this->pay(10_000_000, '2027-01-01');

        $this->assertSame([['on_time', $this->january->id, 10_000_000, 0]], $this->events());
    }

    public function test_reversing_an_earlier_partial_clears_the_completion_event_of_a_later_payment(): void
    {
        $first = $this->pay(4_000_000, '2027-01-05');
        $this->pay(6_000_000, '2027-01-12');

        app(ReversePayment::class)->handle($first, 'Bounced', $this->lease->tenant->landlord->owner);

        $this->assertSame([['overdue', $this->january->id, 4_000_000, 14]], $this->events());
        $this->assertLeaseLedgerMatchesInvoices($this->lease);
    }

    public function test_settling_again_after_a_reversal_leaves_one_live_completion_event(): void
    {
        $first = $this->pay(4_000_000, '2027-01-05');
        $this->pay(6_000_000, '2027-01-12');
        app(ReversePayment::class)->handle($first, 'Bounced', $this->lease->tenant->landlord->owner);

        $this->pay(4_000_000, '2027-01-15');

        $completions = TenantPaymentEvent::query()
            ->where('invoice_id', $this->january->id)
            ->whereIn('kind', [PaymentEventKind::OnTime->value, PaymentEventKind::Late->value])
            ->whereNull('reversed_at')
            ->get();
        $this->assertCount(1, $completions);
        $this->assertSame([PaymentEventKind::Late, 4_000_000, 14], [$completions[0]->kind, $completions[0]->amount->amount, $completions[0]->days_late]);
        $this->assertLeaseLedgerMatchesInvoices($this->lease);
    }

    public function test_events_are_append_only(): void
    {
        $this->pay(10_000_000, '2027-01-10');
        $event = TenantPaymentEvent::query()->firstOrFail();

        foreach ([
            fn () => DB::table('tenant_payment_events')->where('id', $event->id)->update(['amount' => 1]),
            fn () => DB::table('tenant_payment_events')->where('id', $event->id)->delete(),
        ] as $write) {
            try {
                DB::transaction($write);
                $this->fail('The database accepted a change to a payment event.');
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(LogicException::class);
        $event->delete();
    }
}
