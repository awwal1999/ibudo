<?php

namespace Tests\Feature\Billing;

use App\Modules\Billing\Actions\CreateOneOffCharge;
use App\Modules\Billing\Actions\GenerateInvoices;
use App\Modules\Billing\Actions\ProcessOverdueInvoices;
use App\Modules\Billing\Actions\VoidInvoice;
use App\Modules\Billing\Enums\InvoiceStatus;
use App\Modules\Billing\Events\OverdueInvoicesFound;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Payments\Actions\RecordOfflinePayment;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use RuntimeException;
use Tests\Concerns\AssertsLedgerInvariants;
use Tests\Concerns\CreatesLandlords;
use Tests\TestCase;

class OverdueJobTest extends TestCase
{
    use AssertsLedgerInvariants, CreatesLandlords, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-01 09:00:00', 'Africa/Lagos'));
    }

    /**
     * Monthly ₦100,000 lease from 2027-01-01 (no lead time) with its due invoices issued.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function lease(array $attributes = []): Lease
    {
        $landlord = $this->createLandlord();
        $landlord->forceFill(['invoice_lead_days' => 0])->save();
        $unit = Unit::factory()->for(Property::factory()->for($landlord))->create();
        $lease = Lease::factory()->for($unit)->for(Tenant::factory()->for($landlord))->create($attributes + [
            'period' => LeasePeriod::Monthly,
            'rent' => Money::of(10_000_000, 'NGN'),
        ]);
        app(GenerateInvoices::class)->handle($lease);

        return $lease;
    }

    private function statusOf(Invoice $invoice): ?InvoiceStatus
    {
        return $invoice->fresh()?->status;
    }

    public function test_the_job_marks_unpaid_invoices_overdue_the_day_after_they_are_due(): void
    {
        $lease = $this->lease();
        $january = Invoice::query()->firstOrFail();
        $this->assertSame(InvoiceStatus::Open, $january->status);

        $this->artisan('invoices:mark-overdue')
            ->expectsOutput('Marked 0 invoice(s) overdue; added 0 late fee(s); 0 lease(s) failed.')
            ->assertSuccessful();
        $this->assertSame(InvoiceStatus::Open, $this->statusOf($january));

        $this->travelTo(Carbon::parse('2027-01-02 00:15:00', 'Africa/Lagos'));
        $this->artisan('invoices:mark-overdue')
            ->expectsOutput('Marked 1 invoice(s) overdue; added 0 late fee(s); 0 lease(s) failed.')
            ->assertSuccessful();
        $this->assertSame(InvoiceStatus::Overdue, $this->statusOf($january));

        $this->artisan('invoices:mark-overdue')
            ->expectsOutput('Marked 0 invoice(s) overdue; added 0 late fee(s); 0 lease(s) failed.')
            ->assertSuccessful();
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_paid_void_and_not_yet_due_invoices_are_left_alone(): void
    {
        $unpaid = $this->lease();
        $paid = $this->lease();
        $voided = $this->lease();
        app(RecordOfflinePayment::class)->handle($paid, Money::of(10_000_000, 'NGN'), CarbonImmutable::parse('2027-01-01'), null, null, $paid->tenant->landlord->owner);
        $voidInvoice = Invoice::query()->where('lease_id', $voided->id)->firstOrFail();
        app(VoidInvoice::class)->handle($voidInvoice, $voided->tenant->landlord->owner);
        $later = app(CreateOneOffCharge::class)->handle($unpaid, 'Repair', Money::of(5000, 'NGN'), CarbonImmutable::parse('2027-01-05'));

        $this->travelTo(Carbon::parse('2027-01-03 00:15:00', 'Africa/Lagos'));
        $this->artisan('invoices:mark-overdue')
            ->expectsOutput('Marked 1 invoice(s) overdue; added 0 late fee(s); 0 lease(s) failed.')
            ->assertSuccessful();

        $this->assertSame(InvoiceStatus::Overdue, Invoice::query()->where('lease_id', $unpaid->id)->where('kind', 'period')->firstOrFail()->status);
        $this->assertSame(InvoiceStatus::Paid, Invoice::query()->where('lease_id', $paid->id)->firstOrFail()->status);
        $this->assertSame(InvoiceStatus::Void, $this->statusOf($voidInvoice));
        $this->assertSame(InvoiceStatus::Open, $this->statusOf($later));
    }

    public function test_an_ended_lease_with_arrears_is_still_processed(): void
    {
        $lease = $this->lease([
            'starts_on' => '2026-11-01',
            'billing_starts_on' => '2026-11-01',
            'ends_on' => '2026-12-31',
            'status' => LeaseStatus::Ended,
        ]);
        // Simulate rows written before the overdue status existed.
        Invoice::query()->where('lease_id', $lease->id)->update(['status' => 'open']);

        $this->artisan('invoices:mark-overdue')
            ->expectsOutput('Marked 2 invoice(s) overdue; added 0 late fee(s); 0 lease(s) failed.')
            ->assertSuccessful();

        $this->assertSame(2, Invoice::query()->where('lease_id', $lease->id)->where('status', 'overdue')->count());
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_a_run_announces_every_overdue_invoice_of_the_lease(): void
    {
        Event::fake([OverdueInvoicesFound::class]);
        $lease = $this->lease(['starts_on' => '2026-12-01', 'billing_starts_on' => '2026-12-01', 'ends_on' => '2027-11-30']);
        [$december, $january] = Invoice::query()->orderBy('due_on')->get()->all();
        $this->assertSame(InvoiceStatus::Overdue, $december->status);

        $this->travelTo(Carbon::parse('2027-01-02 00:15:00', 'Africa/Lagos'));
        $result = app(ProcessOverdueInvoices::class)->handle($lease);

        $this->assertSame(['overdue' => 1, 'late_fees' => 0], $result);
        Event::assertDispatched(OverdueInvoicesFound::class, fn (OverdueInvoicesFound $event) => $event->leaseId === $lease->id
            && $event->invoiceIds === [$december->id, $january->id]
            && $event->today === '2027-01-02');
    }

    public function test_command_isolates_a_failing_lease_and_exits_with_failure(): void
    {
        Exceptions::fake();
        $first = $this->lease();
        $failing = $this->lease();
        $last = $this->lease();
        Invoice::updating(function (Invoice $invoice) use ($failing): void {
            if ($invoice->lease_id === $failing->id) {
                throw new RuntimeException('Overdue failed.');
            }
        });

        $this->travelTo(Carbon::parse('2027-01-02 00:15:00', 'Africa/Lagos'));
        $this->artisan('invoices:mark-overdue')
            ->expectsOutput("Lease {$failing->id}: Overdue failed.")
            ->expectsOutput('Marked 2 invoice(s) overdue; added 0 late fee(s); 1 lease(s) failed.')
            ->assertFailed();

        $this->assertSame(InvoiceStatus::Overdue, Invoice::query()->where('lease_id', $first->id)->value('status'));
        $this->assertSame(InvoiceStatus::Open, Invoice::query()->where('lease_id', $failing->id)->value('status'));
        $this->assertSame(InvoiceStatus::Overdue, Invoice::query()->where('lease_id', $last->id)->value('status'));
        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'Overdue failed.');
    }

    public function test_command_is_scheduled_after_invoice_generation_without_overlapping(): void
    {
        $events = collect(app(Schedule::class)->events());
        $overdue = $events->first(fn ($e) => str_contains((string) $e->command, 'invoices:mark-overdue'));
        $generate = $events->first(fn ($e) => str_contains((string) $e->command, 'invoices:generate'));

        $this->assertNotNull($overdue);
        $this->assertNotNull($generate);
        $this->assertSame('15 0 * * *', $overdue->expression);
        $this->assertSame('10 0 * * *', $generate->expression);
        $this->assertSame('Africa/Lagos', $overdue->timezone);
        $this->assertTrue($overdue->withoutOverlapping);
    }
}
