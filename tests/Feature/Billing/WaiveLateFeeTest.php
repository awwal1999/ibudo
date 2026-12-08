<?php

namespace Tests\Feature\Billing;

use App\Models\User;
use App\Modules\Admin\Models\AuditLog;
use App\Modules\Billing\Accounting\LeaseAccounts;
use App\Modules\Billing\Actions\GenerateInvoices;
use App\Modules\Billing\Actions\ProcessOverdueInvoices;
use App\Modules\Billing\Enums\InvoiceStatus;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\InvoiceLine;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Payments\Actions\RecordOfflinePayment;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\ManagerScope;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Actions\UpdateLateFee;
use App\Modules\Tenancy\Data\LateFeeSettings;
use App\Modules\Tenancy\Enums\LateFeeType;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\AssertsLedgerInvariants;
use Tests\Concerns\CreatesLandlords;
use Tests\Concerns\CreatesManagers;
use Tests\TestCase;

class WaiveLateFeeTest extends TestCase
{
    use AssertsLedgerInvariants, CreatesLandlords, CreatesManagers, RefreshDatabase;

    private Lease $lease;

    private Property $property;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-01 09:00:00', 'Africa/Lagos'));
        $landlord = $this->createLandlord();
        $landlord->forceFill(['invoice_lead_days' => 0])->save();
        $this->property = Property::factory()->for($landlord)->create();
        $this->lease = Lease::factory()->for(Unit::factory()->for($this->property))->for(Tenant::factory()->for($landlord))->create([
            'period' => LeasePeriod::Monthly,
            'rent' => Money::of(10_000_000, 'NGN'),
        ]);
        app(UpdateLateFee::class)->handle($this->lease, new LateFeeSettings(LateFeeType::Flat, 500_000, 0, true));
        app(GenerateInvoices::class)->handle($this->lease);

        // Jan 2: the January invoice is overdue and gets its ₦5,000 late fee (repeating each period while unpaid).
        $this->travelTo(Carbon::parse('2027-01-02 10:00:00', 'Africa/Lagos'));
        app(ProcessOverdueInvoices::class)->handle($this->lease);
    }

    private function owner(): User
    {
        return $this->lease->tenant->landlord->owner;
    }

    private function fee(): InvoiceLine
    {
        return InvoiceLine::query()->where('type', 'late_fee')->firstOrFail();
    }

    private function invoice(): Invoice
    {
        return Invoice::query()->firstOrFail();
    }

    private function pay(int $amount): void
    {
        app(RecordOfflinePayment::class)->handle($this->lease, Money::of($amount, 'NGN'), CarbonImmutable::parse('2027-01-02'), null, null, $this->owner());
    }

    public function test_owner_waives_an_unpaid_late_fee(): void
    {
        $fee = $this->fee();

        $this->actingAs($this->owner())->post(route('invoice-lines.waive', $fee))->assertSessionHasNoErrors();

        $fee->refresh();
        $this->assertNotNull($fee->waived_at);
        $this->assertSame($this->owner()->id, $fee->waived_by_user_id);
        $invoice = $this->invoice();
        $this->assertSame(10_000_000, $invoice->total->amount);
        $this->assertSame(InvoiceStatus::Overdue, $invoice->status);
        $this->assertSame(10_000_000, app(LeaseAccounts::class)->receivableBalance($this->lease)->amount);
        $this->assertSame(3, Journal::query()->where('reference_type', 'invoice')->where('reference_id', $invoice->id)->count());
        $log = AuditLog::query()->where('action', 'invoice.late_fee_waived')->firstOrFail();
        $this->assertSame(['total' => 10_500_000], $log->before);
        $this->assertSame(10_000_000, $log->after['total'] ?? null);
        $this->assertSame(500_000, $log->after['amount'] ?? null);
        $this->assertSame($this->owner()->id, $log->actor_user_id);
        $this->assertLeaseLedgerMatchesInvoices($this->lease);
    }

    public function test_a_waived_step_is_never_applied_again(): void
    {
        $this->actingAs($this->owner())->post(route('invoice-lines.waive', $this->fee()));

        app(ProcessOverdueInvoices::class)->handle($this->lease);
        $this->travelTo(Carbon::parse('2027-03-10 00:15:00', 'Africa/Lagos'));
        app(ProcessOverdueInvoices::class)->handle($this->lease);

        // Recurring: steps after Jan 1, Feb 1 and Mar 1 are due; step 1 stays waived, steps 2 and 3 are added.
        $fees = InvoiceLine::query()->where('type', 'late_fee')->orderBy('late_fee_seq')->get();
        $this->assertSame([1, 2, 3], $fees->pluck('late_fee_seq')->all());
        $this->assertSame([true, false, false], $fees->map(fn (InvoiceLine $line) => $line->isWaived())->all());
        $this->assertSame(11_000_000, $this->invoice()->total->amount);
        $this->assertLeaseLedgerMatchesInvoices($this->lease);
    }

    public function test_waiving_the_last_unpaid_amount_settles_the_invoice(): void
    {
        $this->pay(10_000_000);
        $this->assertSame(InvoiceStatus::Overdue, $this->invoice()->status);

        $this->actingAs($this->owner())->post(route('invoice-lines.waive', $this->fee()))->assertSessionHasNoErrors();

        $this->assertSame(InvoiceStatus::Paid, $this->invoice()->status);
        $this->assertTrue(app(LeaseAccounts::class)->receivableBalance($this->lease)->isZero());
        $this->assertLeaseLedgerMatchesInvoices($this->lease);
    }

    public function test_a_paid_late_fee_cannot_be_waived(): void
    {
        $this->pay(10_500_000);

        $this->actingAs($this->owner())->post(route('invoice-lines.waive', $this->fee()))
            ->assertSessionHasErrors(['invoice' => 'Payments are applied to this late fee. Reverse a payment first.']);

        $this->assertNull($this->fee()->waived_at);
        $this->assertSame(10_500_000, $this->invoice()->total->amount);
        $this->assertSame(0, AuditLog::query()->where('action', 'invoice.late_fee_waived')->count());
    }

    public function test_only_unwaived_late_fees_can_be_waived(): void
    {
        $rent = InvoiceLine::query()->where('type', 'rent')->firstOrFail();

        $this->actingAs($this->owner())->post(route('invoice-lines.waive', $rent))
            ->assertSessionHasErrors(['invoice' => 'Only late fees can be waived.']);
        $this->actingAs($this->owner())->post(route('invoice-lines.waive', $this->fee()))->assertSessionHasNoErrors();
        $this->actingAs($this->owner())->post(route('invoice-lines.waive', $this->fee()))
            ->assertSessionHasErrors(['invoice' => 'This late fee is already waived.']);

        $this->assertSame(10_000_000, $this->invoice()->total->amount);
        $this->assertLeaseLedgerMatchesInvoices($this->lease);
    }

    public function test_managers_need_charges_manage_in_scope(): void
    {
        $landlord = $this->lease->tenant->landlord;
        $other = Property::factory()->for($landlord)->create();
        $viewer = $this->createManager($landlord, ManagerScope::All, [LandlordPermission::TenantsView, LandlordPermission::PaymentsView])->manager;
        $elsewhere = $this->createManager($landlord, ManagerScope::Selected, [LandlordPermission::TenantsView, LandlordPermission::ChargesManage], [$other])->manager;
        $charges = $this->createManager($landlord, ManagerScope::Selected, [LandlordPermission::TenantsView, LandlordPermission::ChargesManage], [$this->property])->manager;

        $this->actingAs($viewer)->post(route('invoice-lines.waive', $this->fee()))->assertForbidden();
        $this->actingAs($elsewhere)->post(route('invoice-lines.waive', $this->fee()))->assertForbidden();
        $this->actingAs($this->createLandlord()->owner)->post(route('invoice-lines.waive', $this->fee()))->assertForbidden();
        $this->assertNull($this->fee()->waived_at);

        $this->actingAs($charges)->post(route('invoice-lines.waive', $this->fee()))->assertSessionHasNoErrors();
        $this->assertSame($charges->id, AuditLog::query()->where('action', 'invoice.late_fee_waived')->firstOrFail()->actor_user_id);
    }

    public function test_allocation_skips_waived_lines(): void
    {
        $this->actingAs($this->owner())->post(route('invoice-lines.waive', $this->fee()));

        $this->pay(10_000_000);

        $this->assertTrue($this->fee()->paid_amount->isZero());
        $this->assertSame(InvoiceStatus::Paid, $this->invoice()->status);
        $this->assertLeaseLedgerMatchesInvoices($this->lease);
    }
}
