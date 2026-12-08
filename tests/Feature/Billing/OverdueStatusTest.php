<?php

namespace Tests\Feature\Billing;

use App\Modules\Billing\Accounting\LeaseAccounts;
use App\Modules\Billing\Actions\CreateOneOffCharge;
use App\Modules\Billing\Actions\GenerateInvoices;
use App\Modules\Billing\Actions\VoidInvoice;
use App\Modules\Billing\Enums\InvoiceStatus;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Payments\Actions\RecordOfflinePayment;
use App\Modules\Payments\Actions\ReversePayment;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Queries\LeaseAccountSummary;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\AssertsLedgerInvariants;
use Tests\Concerns\CreatesLandlords;
use Tests\TestCase;

class OverdueStatusTest extends TestCase
{
    use AssertsLedgerInvariants, CreatesLandlords, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-15 10:00:00', 'Africa/Lagos'));
    }

    private function lease(int $leadDays = 0): Lease
    {
        $landlord = $this->createLandlord();
        $landlord->forceFill(['invoice_lead_days' => $leadDays])->save();
        $unit = Unit::factory()->for(Property::factory()->for($landlord))->create();

        return Lease::factory()->for($unit)->for(Tenant::factory()->for($landlord))->create([
            'period' => LeasePeriod::Monthly,
            'rent' => Money::of(10_000_000, 'NGN'),
        ]);
    }

    private function pay(Lease $lease, int $amount): Payment
    {
        return app(RecordOfflinePayment::class)->handle($lease, Money::of($amount, 'NGN'), CarbonImmutable::parse('2027-01-15'), null, null, $lease->tenant->landlord->owner);
    }

    private function january(): Invoice
    {
        return Invoice::query()->where('due_on', '2027-01-01')->firstOrFail();
    }

    public function test_a_past_due_invoice_is_issued_overdue_and_a_future_one_open(): void
    {
        $lease = $this->lease(leadDays: 30);

        app(GenerateInvoices::class)->handle($lease);

        [$january, $february] = Invoice::query()->orderBy('due_on')->get()->all();
        $this->assertSame(InvoiceStatus::Overdue, $january->status);
        $this->assertSame(InvoiceStatus::Open, $february->status);
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_a_due_date_of_today_is_not_overdue_yet(): void
    {
        $lease = $this->lease();

        $charge = app(CreateOneOffCharge::class)->handle($lease, 'Repair', Money::of(5000, 'NGN'), CarbonImmutable::parse('2027-01-15'));

        $this->assertSame(InvoiceStatus::Open, $charge->fresh()?->status);
    }

    public function test_a_charge_due_yesterday_is_overdue_when_issued(): void
    {
        $lease = $this->lease();

        $charge = app(CreateOneOffCharge::class)->handle($lease, 'Repair', Money::of(5000, 'NGN'), CarbonImmutable::parse('2027-01-14'));

        $this->assertSame(InvoiceStatus::Overdue, $charge->fresh()?->status);
    }

    public function test_paying_an_overdue_invoice_makes_it_paid_and_a_reversal_makes_it_overdue_again(): void
    {
        $lease = $this->lease();
        app(GenerateInvoices::class)->handle($lease);

        $payment = $this->pay($lease, 10_000_000);
        $this->assertSame(InvoiceStatus::Paid, $this->january()->status);

        app(ReversePayment::class)->handle($payment, 'Bounced', $lease->tenant->landlord->owner);

        $january = $this->january();
        $this->assertSame(InvoiceStatus::Overdue, $january->status);
        $this->assertTrue($january->paid_amount->isZero());
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_a_part_paid_past_due_invoice_reads_overdue_and_keeps_its_paid_amount(): void
    {
        $lease = $this->lease();
        app(GenerateInvoices::class)->handle($lease);

        $this->pay($lease, 4_000_000);

        $january = $this->january();
        $this->assertSame(InvoiceStatus::Overdue, $january->status);
        $this->assertSame(4_000_000, $january->paid_amount->amount);
        $this->assertSame(6_000_000, app(LeaseAccountSummary::class)->for($lease)['outstanding']->amount);
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_an_overdue_invoice_with_no_payments_can_still_be_voided(): void
    {
        $lease = $this->lease();
        app(GenerateInvoices::class)->handle($lease);

        $voided = app(VoidInvoice::class)->handle($this->january(), $lease->tenant->landlord->owner);

        $this->assertSame(InvoiceStatus::Void, $voided->status);
        $this->assertTrue(app(LeaseAccounts::class)->receivableBalance($lease)->isZero());
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }
}
