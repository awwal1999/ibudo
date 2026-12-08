<?php

namespace Tests\Feature\Billing;

use App\Modules\Admin\Models\AuditLog;
use App\Modules\Billing\Accounting\LeaseAccounts;
use App\Modules\Billing\Actions\CreateOneOffCharge;
use App\Modules\Billing\Actions\GenerateInvoices;
use App\Modules\Billing\Actions\ProcessOverdueInvoices;
use App\Modules\Billing\Actions\VoidInvoice;
use App\Modules\Billing\Enums\InvoiceLineType;
use App\Modules\Billing\Enums\InvoiceStatus;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\InvoiceLine;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Payments\Actions\RecordOfflinePayment;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Actions\UpdateLateFee;
use App\Modules\Tenancy\Data\LateFeeSettings;
use App\Modules\Tenancy\Enums\LateFeeType;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\AssertsLedgerInvariants;
use Tests\Concerns\CreatesLandlords;
use Tests\TestCase;

class LateFeeTest extends TestCase
{
    use AssertsLedgerInvariants, CreatesLandlords, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-01 09:00:00', 'Africa/Lagos'));
    }

    /**
     * Monthly ₦100,000 lease from 2027-01-01 with $lateFee; January (due 2027-01-01) is invoiced.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function lease(LateFeeSettings $lateFee, array $attributes = []): Lease
    {
        $landlord = $this->createLandlord();
        $landlord->forceFill(['invoice_lead_days' => 0])->save();
        $unit = Unit::factory()->for(Property::factory()->for($landlord))->create();
        $lease = Lease::factory()->for($unit)->for(Tenant::factory()->for($landlord))->create($attributes + [
            'period' => LeasePeriod::Monthly,
            'rent' => Money::of(10_000_000, 'NGN'),
        ]);
        app(UpdateLateFee::class)->handle($lease, $lateFee);
        app(GenerateInvoices::class)->handle($lease);

        return $lease;
    }

    private function flat(int $graceDays = 3, bool $recurring = false): LateFeeSettings
    {
        return new LateFeeSettings(LateFeeType::Flat, 500_000, $graceDays, $recurring);
    }

    /**
     * @return array{overdue: int, late_fees: int}
     */
    private function runOn(string $date, Lease $lease): array
    {
        $this->travelTo(Carbon::parse("{$date} 00:15:00", 'Africa/Lagos'));

        return app(ProcessOverdueInvoices::class)->handle($lease);
    }

    private function pay(Lease $lease, int $amount, string $paidOn): void
    {
        app(RecordOfflinePayment::class)->handle($lease, Money::of($amount, 'NGN'), CarbonImmutable::parse($paidOn), null, null, $lease->tenant->landlord->owner);
    }

    private function january(Lease $lease): Invoice
    {
        return Invoice::query()->where('lease_id', $lease->id)->where('due_on', '2027-01-01')->where('kind', 'period')->firstOrFail();
    }

    /**
     * @return list<int>
     */
    private function fees(Lease $lease): array
    {
        return InvoiceLine::query()
            ->whereIn('invoice_id', Invoice::query()->where('lease_id', $lease->id)->select('id'))
            ->where('type', InvoiceLineType::LateFee->value)
            ->orderBy('late_fee_seq')
            ->toBase()
            ->pluck('amount')
            ->map(fn (mixed $amount) => (int) $amount)
            ->all();
    }

    public function test_no_fee_during_the_grace_days(): void
    {
        $lease = $this->lease($this->flat(graceDays: 3));

        $this->assertSame(['overdue' => 1, 'late_fees' => 0], $this->runOn('2027-01-04', $lease));
        $this->assertSame([], $this->fees($lease));
    }

    public function test_a_flat_fee_is_added_once_after_the_grace_days(): void
    {
        $lease = $this->lease($this->flat(graceDays: 3));

        $this->assertSame(['overdue' => 1, 'late_fees' => 1], $this->runOn('2027-01-05', $lease));

        $january = $this->january($lease)->load('lines');
        $fee = $january->lines->last();
        $this->assertSame(InvoiceLineType::LateFee, $fee?->type);
        $this->assertSame('Late fee', $fee->name);
        $this->assertSame(1, $fee->late_fee_seq);
        $this->assertSame(500_000, $fee->amount->amount);
        $this->assertSame(10_500_000, $january->total->amount);
        $this->assertSame(InvoiceStatus::Overdue, $january->status);
        $this->assertSame(10_500_000, app(LeaseAccounts::class)->receivableBalance($lease)->amount);
        $this->assertSame(2, Journal::query()->where('reference_type', 'invoice')->where('reference_id', $january->id)->count());
        $log = AuditLog::query()->where('action', 'invoice.late_fee_applied')->firstOrFail();
        $this->assertNull($log->actor_user_id);
        $this->assertSame(['total' => 10_000_000], $log->before);
        $this->assertSame(10_500_000, $log->after['total'] ?? null);
        $this->assertSame($lease->landlord_id, $log->landlord_id);

        $this->assertSame(0, $this->runOn('2027-01-05', $lease)['late_fees']);
        $this->assertSame(0, $this->runOn('2027-03-10', $lease)['late_fees']);
        $this->assertSame([500_000], $this->fees($lease));
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_a_recurring_fee_repeats_each_lease_period_and_catches_up_missed_days(): void
    {
        $lease = $this->lease($this->flat(graceDays: 3, recurring: true));

        // Job down since January: steps after Jan 4, Feb 4 and Mar 4 are all due on Mar 10.
        $this->assertSame(3, $this->runOn('2027-03-10', $lease)['late_fees']);
        $this->assertSame(['Late fee', 'Late fee 2', 'Late fee 3'], InvoiceLine::query()->where('type', 'late_fee')->orderBy('late_fee_seq')->pluck('name')->all());
        $this->assertSame(0, $this->runOn('2027-04-04', $lease)['late_fees']);
        $this->assertSame(1, $this->runOn('2027-04-05', $lease)['late_fees']);
        $this->assertSame([500_000, 500_000, 500_000, 500_000], $this->fees($lease));
        $this->assertSame(12_000_000, $this->january($lease)->total->amount);
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_a_percentage_fee_is_a_share_of_unpaid_rent_and_dues(): void
    {
        $lease = $this->lease(new LateFeeSettings(LateFeeType::Percent, 525, 0, false));
        $this->pay($lease, 4_000_000, '2027-01-01');

        $this->runOn('2027-01-02', $lease);

        // 5.25% of the ₦60,000 still unpaid.
        $this->assertSame([315_000], $this->fees($lease));
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_a_percentage_fee_is_at_least_one_kobo(): void
    {
        $lease = $this->lease(new LateFeeSettings(LateFeeType::Percent, 1, 0, false));
        $this->pay($lease, 9_999_900, '2027-01-01');

        $this->runOn('2027-01-02', $lease);

        $this->assertSame([1], $this->fees($lease));
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_fees_stop_when_the_invoice_is_paid_or_void(): void
    {
        $paid = $this->lease($this->flat(graceDays: 3, recurring: true));
        $this->runOn('2027-01-05', $paid);
        $this->pay($paid, 10_500_000, '2027-01-05');
        $this->assertSame(InvoiceStatus::Paid, $this->january($paid)->status);

        $voided = $this->lease($this->flat(graceDays: 3, recurring: true));
        app(VoidInvoice::class)->handle($this->january($voided), $voided->tenant->landlord->owner);

        $this->assertSame(0, $this->runOn('2027-03-10', $paid)['late_fees']);
        $this->assertSame(0, $this->runOn('2027-03-10', $voided)['late_fees']);
        $this->assertSame([500_000], $this->fees($paid));
        $this->assertSame([], $this->fees($voided));
        $this->assertLeaseLedgerMatchesInvoices($paid);
        $this->assertLeaseLedgerMatchesInvoices($voided);
    }

    public function test_one_off_charges_never_get_late_fees(): void
    {
        $lease = $this->lease($this->flat(graceDays: 0));
        $charge = app(CreateOneOffCharge::class)->handle($lease, 'Repair', Money::of(200_000, 'NGN'), CarbonImmutable::parse('2027-01-01'));

        $this->runOn('2027-01-10', $lease);

        $this->assertSame(InvoiceStatus::Overdue, $charge->fresh()?->status);
        $this->assertSame(0, InvoiceLine::query()->where('invoice_id', $charge->id)->where('type', 'late_fee')->count());
        $this->assertSame([500_000], $this->fees($lease));
    }

    public function test_an_ended_lease_keeps_accruing_on_its_arrears(): void
    {
        $lease = $this->lease($this->flat(graceDays: 3, recurring: true), ['ends_on' => '2027-01-31']);
        $this->travelTo(Carbon::parse('2027-02-02 00:05:00', 'Africa/Lagos'));
        $this->artisan('leases:sync-statuses')->assertSuccessful();
        $this->assertSame(LeaseStatus::Ended, $lease->fresh()?->status);

        $this->assertSame(3, $this->runOn('2027-03-10', $lease)['late_fees']);
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_settings_are_read_when_each_fee_is_applied(): void
    {
        $lease = $this->lease($this->flat(graceDays: 0, recurring: true));
        $this->runOn('2027-01-02', $lease);

        app(UpdateLateFee::class)->handle($lease, new LateFeeSettings(LateFeeType::Percent, 1_000, 0, true));
        $this->runOn('2027-02-02', $lease);

        app(UpdateLateFee::class)->handle($lease, LateFeeSettings::none());
        $this->runOn('2027-04-02', $lease);

        // Step 1 flat ₦5,000; step 2 is 10% of the unpaid ₦100,000 rent (late fees excluded); then off.
        $this->assertSame([500_000, 1_000_000], $this->fees($lease));
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_no_further_fees_once_only_late_fees_are_unpaid(): void
    {
        $lease = $this->lease($this->flat(graceDays: 0, recurring: true));
        $this->runOn('2027-01-02', $lease);
        $this->pay($lease, 10_000_000, '2027-01-02');

        // Still overdue (the fee is unpaid) and three steps are due by Mar 10, but rent is settled: no fee on a fee.
        $this->assertSame(0, $this->runOn('2027-03-10', $lease)['late_fees']);
        $this->assertSame([500_000], $this->fees($lease));
        $this->assertSame(InvoiceStatus::Overdue, $this->january($lease)->status);
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_payments_pay_rent_before_the_late_fee(): void
    {
        $lease = $this->lease($this->flat(graceDays: 0));
        $this->runOn('2027-01-02', $lease);

        $this->pay($lease, 10_000_000, '2027-01-02');

        $january = $this->january($lease)->load('lines');
        $this->assertSame(10_000_000, $january->lines[0]->paid_amount->amount);
        $this->assertTrue($january->lines[1]->paid_amount->isZero());
        $this->assertSame(InvoiceStatus::Overdue, $january->status);
        $this->assertSame(500_000, $january->outstanding()->amount);
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_the_command_adds_due_fees(): void
    {
        $lease = $this->lease($this->flat(graceDays: 3));
        $this->travelTo(Carbon::parse('2027-01-05 00:15:00', 'Africa/Lagos'));

        $this->artisan('invoices:mark-overdue')
            ->expectsOutput('Marked 1 invoice(s) overdue; added 1 late fee(s); 0 lease(s) failed.')
            ->assertSuccessful();

        $this->assertSame([500_000], $this->fees($lease));
    }

    public function test_the_database_allows_one_fee_per_step(): void
    {
        $lease = $this->lease($this->flat(graceDays: 0));
        $this->runOn('2027-01-02', $lease);
        $january = $this->january($lease);

        $this->expectException(QueryException::class);

        $line = new InvoiceLine;
        $line->forceFill([
            'invoice_id' => $january->id,
            'type' => InvoiceLineType::LateFee,
            'name' => 'Late fee',
            'amount' => Money::of(500_000, 'NGN'),
            'paid_amount' => Money::zero('NGN'),
            'late_fee_seq' => 1,
        ])->save();
    }
}
