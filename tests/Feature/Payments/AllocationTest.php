<?php

namespace Tests\Feature\Payments;

use App\Modules\Billing\Accounting\LeaseAccounts;
use App\Modules\Billing\Actions\GenerateInvoices;
use App\Modules\Billing\Actions\IssueInvoice;
use App\Modules\Billing\Data\InvoiceLineData;
use App\Modules\Billing\Enums\InvoiceKind;
use App\Modules\Billing\Enums\InvoiceLineType;
use App\Modules\Billing\Enums\InvoiceStatus;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Ledger\Exceptions\UnbalancedJournalException;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Payments\Actions\RecordOfflinePayment;
use App\Modules\Payments\Actions\ReversePayment;
use App\Modules\Payments\Allocation\AllocateLeasePayments;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\PaymentNotReversibleException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentAllocation;
use App\Modules\Payments\Queries\LeaseAccountSummary;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\IdempotencyKeyConflict;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\AssertsLedgerInvariants;
use Tests\Concerns\CreatesLandlords;
use Tests\TestCase;

class AllocationTest extends TestCase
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

    private function record(Lease $lease, int $amount, string $paidOn = '2027-01-15', ?UploadedFile $proof = null): Payment
    {
        return app(RecordOfflinePayment::class)->handle(
            $lease,
            Money::of($amount, 'NGN'),
            CarbonImmutable::parse($paidOn),
            null,
            $proof,
            $lease->tenant->landlord->owner,
        );
    }

    /**
     * @param  list<InvoiceLineData>  $lines
     */
    private function oneOff(Lease $lease, string $dueOn, array $lines): Invoice
    {
        return app(IssueInvoice::class)->handle($lease, InvoiceKind::OneOff, null, CarbonImmutable::parse($dueOn), $lines);
    }

    public function test_payment_posts_the_ledger_and_pays_the_oldest_invoice_first(): void
    {
        $lease = $this->lease(leadDays: 30);
        app(GenerateInvoices::class)->handle($lease);

        $payment = $this->record($lease, 15_000_000);

        [$january, $february] = Invoice::query()->orderBy('due_on')->get()->all();
        $this->assertSame(InvoiceStatus::Paid, $january->status);
        $this->assertSame(InvoiceStatus::PartiallyPaid, $february->status);
        $this->assertSame(5_000_000, $february->paid_amount->amount);
        $this->assertSame(PaymentStatus::Succeeded, $payment->status);
        $this->assertSame(5_000_000, app(LeaseAccounts::class)->receivableBalance($lease)->amount);
        $journal = Journal::query()->where('reference_type', $payment->getMorphClass())->where('reference_id', $payment->id)->firstOrFail();
        $this->assertCount(2, $journal->entries);
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_lines_are_paid_rent_then_dues_then_one_off(): void
    {
        $lease = $this->lease();
        $invoice = $this->oneOff($lease, '2027-01-15', [
            new InvoiceLineData(InvoiceLineType::OneOff, 'Repair', Money::of(300, 'NGN')),
            new InvoiceLineData(InvoiceLineType::Dues, 'Service', Money::of(200, 'NGN')),
            new InvoiceLineData(InvoiceLineType::Rent, 'Rent', Money::of(1000, 'NGN')),
        ]);

        $this->record($lease, 1100);

        $paid = $invoice->lines()->get()->mapWithKeys(fn ($line) => [$line->type->value => $line->paid_amount->amount])->all();
        $this->assertSame(['rent' => 1000, 'dues' => 100, 'one_off' => 0], $paid);
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_invoices_are_paid_by_due_date_then_id(): void
    {
        $lease = $this->lease();
        $line = fn () => [new InvoiceLineData(InvoiceLineType::OneOff, 'Charge', Money::of(1000, 'NGN'))];
        $march = $this->oneOff($lease, '2027-03-01', $line());
        $febFirst = $this->oneOff($lease, '2027-02-01', $line());
        $febSecond = $this->oneOff($lease, '2027-02-01', $line());

        $this->record($lease, 1500);

        $this->assertSame(InvoiceStatus::Paid, $febFirst->fresh()?->status);
        $this->assertSame(InvoiceStatus::PartiallyPaid, $febSecond->fresh()?->status);
        $this->assertSame(InvoiceStatus::Open, $march->fresh()?->status);
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_overpayment_becomes_credit_and_is_applied_to_the_next_invoice(): void
    {
        $lease = $this->lease();
        app(GenerateInvoices::class)->handle($lease);

        $this->record($lease, 15_000_000);

        $summary = app(LeaseAccountSummary::class)->for($lease);
        $this->assertSame(5_000_000, $summary['credit']->amount);
        $this->assertSame(0, $summary['outstanding']->amount);
        $this->assertSame(-5_000_000, $summary['balance']->amount);
        $this->assertLeaseLedgerMatchesInvoices($lease);

        $this->travelTo(Carbon::parse('2027-02-01 00:10:00', 'Africa/Lagos'));
        app(GenerateInvoices::class)->handle($lease);

        $february = Invoice::query()->where('due_on', '2027-02-01')->firstOrFail();
        $this->assertSame(InvoiceStatus::PartiallyPaid, $february->status);
        $this->assertSame(5_000_000, $february->paid_amount->amount);
        $this->assertSame(0, app(LeaseAccountSummary::class)->for($lease)['credit']->amount);
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_the_oldest_payment_is_used_first(): void
    {
        $lease = $this->lease();
        $later = $this->record($lease, 3000, '2027-01-10');
        $earlier = $this->record($lease, 3000, '2027-01-05');
        $this->oneOff($lease, '2027-01-15', [new InvoiceLineData(InvoiceLineType::OneOff, 'Charge', Money::of(4000, 'NGN'))]);

        app(AllocateLeasePayments::class)->handle($lease->id);

        $this->assertSame(3000, (int) PaymentAllocation::where('payment_id', $earlier->id)->sum('amount'));
        $this->assertSame(1000, (int) PaymentAllocation::where('payment_id', $later->id)->sum('amount'));
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_allocation_is_idempotent(): void
    {
        $lease = $this->lease();
        app(GenerateInvoices::class)->handle($lease);
        $this->record($lease, 4_000_000);
        $count = PaymentAllocation::count();

        app(AllocateLeasePayments::class)->handle($lease->id);
        app(AllocateLeasePayments::class)->handle($lease->id);

        $this->assertSame($count, PaymentAllocation::count());
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_reversal_releases_allocations_and_reapplies_other_credit(): void
    {
        $lease = $this->lease();
        app(GenerateInvoices::class)->handle($lease);
        $first = $this->record($lease, 6_000_000, '2027-01-10');
        $this->record($lease, 6_000_000, '2027-01-12');
        $owner = $lease->tenant->landlord->owner;

        $reversed = app(ReversePayment::class)->handle($first, 'Cheque bounced', $owner);

        $this->assertSame(PaymentStatus::Reversed, $reversed->status);
        $this->assertSame('Cheque bounced', $reversed->reversal_reason);
        $this->assertSame($owner->id, $reversed->reversed_by_user_id);
        $this->assertNotNull($reversed->reversed_at);
        $this->assertSame(0, PaymentAllocation::where('payment_id', $first->id)->count());
        $january = Invoice::query()->firstOrFail();
        $this->assertSame(InvoiceStatus::PartiallyPaid, $january->status);
        $this->assertSame(6_000_000, $january->paid_amount->amount);
        $this->assertSame(4_000_000, app(LeaseAccounts::class)->receivableBalance($lease)->amount);
        $this->assertSame(2, Journal::query()->where('reference_type', $first->getMorphClass())->where('reference_id', $first->id)->count());
        $this->assertLeaseLedgerMatchesInvoices($lease);

        $this->expectException(PaymentNotReversibleException::class);
        app(ReversePayment::class)->handle($reversed, 'Again', $owner);
    }

    public function test_proof_is_stored_on_the_private_disk(): void
    {
        Storage::fake('local');
        $lease = $this->lease();

        $payment = $this->record($lease, 1000, proof: UploadedFile::fake()->create('receipt.pdf', 100, 'application/pdf'));

        $this->assertNotNull($payment->proof_path);
        $this->assertStringStartsWith("payment-proofs/{$lease->landlord_id}/", $payment->proof_path);
        Storage::disk('local')->assertExists($payment->proof_path);
    }

    public function test_proof_is_deleted_when_recording_fails(): void
    {
        Storage::fake('local');
        $lease = $this->lease();

        try {
            app(RecordOfflinePayment::class)->handle(
                $lease,
                Money::of(1000, 'USD'),
                CarbonImmutable::parse('2027-01-15'),
                null,
                UploadedFile::fake()->create('receipt.pdf', 100, 'application/pdf'),
                $lease->tenant->landlord->owner,
            );
            $this->fail('A payment in the wrong currency was recorded.');
        } catch (UnbalancedJournalException) {
            $this->assertSame([], Storage::disk('local')->allFiles());
            $this->assertSame(0, Payment::count());
        }
    }

    public function test_a_repeated_idempotency_key_returns_the_existing_payment(): void
    {
        Storage::fake('local');
        $lease = $this->lease();
        $owner = $lease->tenant->landlord->owner;
        $key = '8f14e45f-ceea-4e7a-9d3b-1d2c3b4a5f60';
        $record = fn () => app(RecordOfflinePayment::class)->handle(
            $lease,
            Money::of(1000, 'NGN'),
            CarbonImmutable::parse('2027-01-15'),
            null,
            UploadedFile::fake()->create('receipt.pdf', 10, 'application/pdf'),
            $owner,
            $key,
        );

        $first = $record();
        $second = $record();

        $this->assertTrue($first->wasRecentlyCreated);
        $this->assertFalse($second->wasRecentlyCreated);
        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Payment::count());
        $this->assertSame(1, Journal::query()->where('reference_type', $first->getMorphClass())->count());
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->assertLeaseLedgerMatchesInvoices($lease);

        // The same key on another lease of the landlord is a conflict, not a replay.
        $other = Lease::factory()
            ->for(Unit::factory()->for(Property::factory()->for($lease->tenant->landlord)))
            ->create(['period' => LeasePeriod::Monthly, 'rent' => Money::of(10_000_000, 'NGN')]);
        $this->expectException(IdempotencyKeyConflict::class);
        app(RecordOfflinePayment::class)->handle($other, Money::of(1000, 'NGN'), CarbonImmutable::parse('2027-01-15'), null, null, $owner, $key);
    }
}
