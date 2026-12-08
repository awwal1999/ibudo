<?php

namespace Tests\Feature\Billing;

use App\Modules\Billing\Accounting\LeaseAccounts;
use App\Modules\Billing\Actions\CreateOneOffCharge;
use App\Modules\Billing\Actions\GenerateInvoices;
use App\Modules\Billing\Actions\VoidInvoice;
use App\Modules\Billing\Enums\InvoiceKind;
use App\Modules\Billing\Enums\InvoiceLineType;
use App\Modules\Billing\Enums\InvoiceStatus;
use App\Modules\Billing\Exceptions\InvoiceNotVoidableException;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Payments\Actions\RecordOfflinePayment;
use App\Modules\Payments\Queries\LeaseAccountSummary;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\IdempotencyKeyConflict;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Exception;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use LogicException;
use Tests\Concerns\AssertsLedgerInvariants;
use Tests\Concerns\CreatesLandlords;
use Tests\TestCase;

class OneOffAndVoidTest extends TestCase
{
    use AssertsLedgerInvariants, CreatesLandlords, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-15 10:00:00', 'Africa/Lagos'));
    }

    private function lease(): Lease
    {
        $landlord = $this->createLandlord();
        $landlord->forceFill(['invoice_lead_days' => 0])->save();
        $unit = Unit::factory()->for(Property::factory()->for($landlord))->create();

        return Lease::factory()->for($unit)->for(Tenant::factory()->for($landlord))->create([
            'period' => LeasePeriod::Monthly,
            'rent' => Money::of(10_000_000, 'NGN'),
        ]);
    }

    public function test_one_off_charge_is_a_standalone_posted_invoice_that_uses_credit(): void
    {
        $lease = $this->lease();
        app(RecordOfflinePayment::class)->handle($lease, Money::of(5000, 'NGN'), CarbonImmutable::parse('2027-01-10'), null, null, $lease->tenant->landlord->owner);

        $invoice = app(CreateOneOffCharge::class)->handle($lease, 'Broken window', Money::of(3000, 'NGN'), CarbonImmutable::parse('2027-01-20'));

        $invoice->refresh()->load('lines');
        $this->assertSame(InvoiceKind::OneOff, $invoice->kind);
        $this->assertNull($invoice->period_start);
        $this->assertSame('2027-01-20', $invoice->due_on->toDateString());
        $this->assertCount(1, $invoice->lines);
        $this->assertSame(InvoiceLineType::OneOff, $invoice->lines[0]->type);
        $this->assertSame('Broken window', $invoice->lines[0]->name);
        $this->assertSame(InvoiceStatus::Paid, $invoice->status);
        $this->assertSame(2000, app(LeaseAccountSummary::class)->for($lease)['credit']->amount);
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_a_repeated_idempotency_key_returns_the_existing_charge(): void
    {
        $lease = $this->lease();
        $key = '0b6f8f3e-5a7c-4d2e-9f1a-2b3c4d5e6f70';
        $charge = fn () => app(CreateOneOffCharge::class)->handle($lease, 'Key', Money::of(500, 'NGN'), CarbonImmutable::parse('2027-01-20'), $key);

        $first = $charge();
        $second = $charge();

        $this->assertTrue($first->wasRecentlyCreated);
        $this->assertFalse($second->wasRecentlyCreated);
        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Invoice::count());
        $this->assertSame(1, Journal::count());
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_voiding_reverses_the_ledger_and_the_period_is_not_billed_again(): void
    {
        $lease = $this->lease();
        app(GenerateInvoices::class)->handle($lease);
        $invoice = Invoice::query()->firstOrFail();
        $owner = $lease->tenant->landlord->owner;

        $voided = app(VoidInvoice::class)->handle($invoice, $owner);

        $this->assertSame(InvoiceStatus::Void, $voided->status);
        $this->assertNotNull($voided->voided_at);
        $this->assertSame($owner->id, $voided->voided_by_user_id);
        $this->assertTrue(app(LeaseAccounts::class)->receivableBalance($lease)->isZero());
        $this->assertSame(2, Journal::query()->where('reference_type', $invoice->getMorphClass())->where('reference_id', $invoice->id)->count());

        app(GenerateInvoices::class)->handle($lease);
        $this->assertSame(1, Invoice::count());
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_invoices_with_payments_or_already_void_cannot_be_voided(): void
    {
        $lease = $this->lease();
        $owner = $lease->tenant->landlord->owner;
        app(GenerateInvoices::class)->handle($lease);
        $paid = Invoice::query()->firstOrFail();
        app(RecordOfflinePayment::class)->handle($lease, Money::of(100, 'NGN'), CarbonImmutable::parse('2027-01-15'), null, null, $owner);
        $charge = app(CreateOneOffCharge::class)->handle($lease, 'Fee', Money::of(500, 'NGN'), CarbonImmutable::parse('2027-01-15'));
        app(VoidInvoice::class)->handle($charge, $owner);

        foreach ([[$paid, 'Only invoices with no payments applied can be voided. Reverse the payments first.'], [$charge, 'This invoice is already void.']] as [$invoice, $message]) {
            try {
                app(VoidInvoice::class)->handle($invoice, $owner);
                $this->fail('Voided an invoice that should not be voidable.');
            } catch (InvoiceNotVoidableException $e) {
                $this->assertSame($message, $e->getMessage());
            }
        }

        $this->assertSame(InvoiceStatus::PartiallyPaid, $paid->fresh()?->status);
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_a_retry_after_cancel_replays_and_a_new_charge_on_a_cancelled_lease_is_refused(): void
    {
        $lease = $this->lease();
        $key = '5d1f0c7e-2b9a-4e63-8c14-7a6b5c4d3e2f';
        $first = app(CreateOneOffCharge::class)->handle($lease, 'Key', Money::of(500, 'NGN'), CarbonImmutable::parse('2027-01-20'), $key);

        $lease->forceFill(['terminated_on' => $lease->starts_on->subDay()])->save();

        $second = app(CreateOneOffCharge::class)->handle($lease, 'Key', Money::of(500, 'NGN'), CarbonImmutable::parse('2027-01-20'), $key);
        $this->assertFalse($second->wasRecentlyCreated);
        $this->assertSame($first->id, $second->id);

        $this->expectException(LogicException::class);
        app(CreateOneOffCharge::class)->handle($lease, 'Other', Money::of(500, 'NGN'), CarbonImmutable::parse('2027-01-20'), '9a8b7c6d-5e4f-4a3b-8c2d-1e0f9a8b7c6d');
    }

    public function test_a_key_used_on_another_lease_is_a_conflict(): void
    {
        $lease = $this->lease();
        $other = Lease::factory()
            ->for(Unit::factory()->for(Property::factory()->for($lease->tenant->landlord)))
            ->create(['period' => LeasePeriod::Monthly, 'rent' => Money::of(10_000_000, 'NGN')]);
        $key = '3e2d1c0b-9a8f-4b7e-6d5c-4b3a2f1e0d9c';
        app(CreateOneOffCharge::class)->handle($lease, 'Key', Money::of(500, 'NGN'), CarbonImmutable::parse('2027-01-20'), $key);

        $this->expectException(IdempotencyKeyConflict::class);
        app(CreateOneOffCharge::class)->handle($other, 'Key', Money::of(500, 'NGN'), CarbonImmutable::parse('2027-01-20'), $key);
    }

    public function test_a_unique_violation_that_is_not_the_key_is_rethrown(): void
    {
        $lease = $this->lease();
        Invoice::creating(function (): void {
            throw new UniqueConstraintViolationException('pgsql', 'insert into invoices', [], new Exception('some other unique index'));
        });

        $this->expectException(UniqueConstraintViolationException::class);
        app(CreateOneOffCharge::class)->handle($lease, 'Key', Money::of(500, 'NGN'), CarbonImmutable::parse('2027-01-20'), '7c6b5a49-3827-4f16-9e05-d4c3b2a19087');
    }
}
