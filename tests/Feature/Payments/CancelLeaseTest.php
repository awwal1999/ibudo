<?php

namespace Tests\Feature\Payments;

use App\Models\User;
use App\Modules\Admin\Models\AuditLog;
use App\Modules\Billing\Actions\CreateOneOffCharge;
use App\Modules\Billing\Enums\InvoiceStatus;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Identity\Enums\Role;
use App\Modules\Payments\Actions\RecordOfflinePayment;
use App\Modules\Payments\Actions\ReversePayment;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\ManagerScope;
use App\Modules\Portfolio\Models\Landlord;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\AssertsLedgerInvariants;
use Tests\Concerns\CreatesLandlords;
use Tests\Concerns\CreatesManagers;
use Tests\TestCase;

class CancelLeaseTest extends TestCase
{
    use AssertsLedgerInvariants, CreatesLandlords, CreatesManagers, RefreshDatabase;

    private const OUTSIDE_WINDOW = 'Only a lease that has not started, is still in its first rent period or was added in the last 7 days can be cancelled.';

    private Landlord $landlord;

    private Unit $unit;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-15 10:00:00', 'Africa/Lagos'));
        $this->landlord = $this->createLandlord();
        $this->unit = Unit::factory()->for(Property::factory()->for($this->landlord))->create();
        $this->tenant = Tenant::factory()->for($this->landlord)->create();
    }

    /**
     * An upcoming annual lease created through the app, so its first invoice is issued (lead time 30 days).
     */
    private function createLease(string $rent = '1,000,000'): Lease
    {
        $this->actingAs($this->landlord->owner)->post(route('leases.store'), [
            'unit_id' => $this->unit->id, 'tenant_id' => $this->tenant->id, 'starts_on' => '2027-02-01',
            'ends_on' => '2028-01-31', 'period' => 'annual', 'rent' => $rent,
        ])->assertSessionHasNoErrors();

        return Lease::query()->where('unit_id', $this->unit->id)->latest('id')->firstOrFail();
    }

    public function test_owner_cancels_a_mistaken_lease_and_creates_it_again(): void
    {
        $lease = $this->createLease('100,000');
        $invoice = Invoice::query()->where('lease_id', $lease->id)->firstOrFail();

        $this->actingAs($this->landlord->owner)->post(route('leases.cancel', $lease))
            ->assertRedirect(route('tenants.show', $this->tenant))
            ->assertSessionHasNoErrors();

        $lease->refresh();
        $this->assertSame(LeaseStatus::Ended, $lease->status);
        $this->assertSame('2027-01-31', $lease->terminated_on?->toDateString());
        $this->assertTrue($lease->isCancelled());
        $this->assertSame(InvoiceStatus::Void, $invoice->fresh()?->status);
        $this->assertLeaseLedgerMatchesInvoices($lease);
        $log = AuditLog::query()->where('action', 'lease.cancelled')->firstOrFail();
        $this->assertSame([$invoice->id], $log->after['voided_invoice_ids'] ?? null);

        // A cancelled lease takes no payments or charges.
        $this->actingAs($this->landlord->owner)->post(route('payments.store', $lease), [
            'amount' => '1,000', 'paid_on' => '2027-01-15', 'idempotency_key' => (string) Str::uuid(),
        ])->assertForbidden();
        $this->actingAs($this->landlord->owner)->post(route('invoices.store', $lease), [
            'name' => 'Fee', 'amount' => '1,000', 'idempotency_key' => (string) Str::uuid(),
        ])->assertForbidden();

        $replacement = $this->createLease('1,000,000');
        $this->assertNotSame($lease->id, $replacement->id);
        $this->assertSame(LeaseStatus::Upcoming, $replacement->status);
        $this->assertSame(1, Invoice::query()->where('lease_id', $replacement->id)->count());

        $this->actingAs($this->landlord->owner)->post(route('leases.cancel', $lease))
            ->assertSessionHasErrors(['lease' => 'This lease is already cancelled.']);
    }

    public function test_a_lease_with_succeeded_payments_cannot_be_cancelled_until_they_are_reversed(): void
    {
        $lease = $this->createLease();
        $owner = $this->landlord->owner;
        $payment = app(RecordOfflinePayment::class)->handle($lease, Money::of(1000, 'NGN'), CarbonImmutable::parse('2027-01-15'), null, null, $owner);

        $this->actingAs($owner)->get(route('leases.show', $lease))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.cancel', false));
        $this->actingAs($owner)->post(route('leases.cancel', $lease))
            ->assertSessionHasErrors(['lease' => "Reverse this lease's payments before cancelling it."]);
        $this->assertFalse($lease->fresh()?->isCancelled());

        app(ReversePayment::class)->handle($payment, 'Wrong lease', $owner);

        $this->actingAs($owner)->get(route('leases.show', $lease))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.cancel', true));
        $this->actingAs($owner)->post(route('leases.cancel', $lease))->assertSessionHasNoErrors();
        $this->assertTrue($lease->fresh()?->isCancelled());
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_cancelling_voids_one_off_and_period_invoices_together(): void
    {
        $lease = $this->createLease();
        $oneOff = app(CreateOneOffCharge::class)->handle($lease, 'Repair', Money::of(500_000, 'NGN'), CarbonImmutable::parse('2027-01-20'));
        $period = Invoice::query()->where('lease_id', $lease->id)->where('kind', 'period')->firstOrFail();

        $this->actingAs($this->landlord->owner)->post(route('leases.cancel', $lease))->assertSessionHasNoErrors();

        $this->assertSame(InvoiceStatus::Void, $period->fresh()?->status);
        $this->assertSame(InvoiceStatus::Void, $oneOff->fresh()?->status);
        $this->assertSame([$period->id, $oneOff->id], AuditLog::query()->where('action', 'lease.cancelled')->firstOrFail()->after['voided_invoice_ids'] ?? null);
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_an_unvoidable_invoice_is_a_form_error_and_nothing_changes(): void
    {
        $lease = $this->createLease();
        $invoice = Invoice::query()->where('lease_id', $lease->id)->firstOrFail();
        // Unreachable through the app (paid_amount without a succeeded payment); forced to cover the guard.
        DB::table('invoices')->where('id', $invoice->id)->update(['paid_amount' => 1, 'status' => 'partially_paid']);

        $this->actingAs($this->landlord->owner)->post(route('leases.cancel', $lease))
            ->assertSessionHasErrors(['lease' => 'Only invoices with no payments applied can be voided. Reverse the payments first.']);

        $this->assertFalse($lease->fresh()?->isCancelled());
        $this->assertSame(InvoiceStatus::PartiallyPaid, $invoice->fresh()?->status);
        $this->assertSame(0, AuditLog::query()->where('action', 'lease.cancelled')->count());
    }

    public function test_only_upcoming_leases_or_leases_in_their_first_period_can_be_cancelled(): void
    {
        $inFirstPeriod = Lease::factory()->for(Unit::factory()->for(Property::factory()->for($this->landlord)))->create([
            'starts_on' => '2027-01-01', 'ends_on' => '2027-12-31', 'period' => LeasePeriod::Monthly,
        ]);
        $pastFirstPeriod = Lease::factory()->for(Unit::factory()->for(Property::factory()->for($this->landlord)))->create([
            'starts_on' => '2026-11-01', 'ends_on' => '2027-10-31', 'period' => LeasePeriod::Monthly,
            'created_at' => '2026-11-01 09:00:00',
        ]);
        $owner = $this->landlord->owner;

        $this->actingAs($owner)->get(route('leases.show', $pastFirstPeriod))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.cancel', false));
        $this->actingAs($owner)->post(route('leases.cancel', $pastFirstPeriod))
            ->assertSessionHasErrors(['lease' => self::OUTSIDE_WINDOW]);
        $this->assertFalse($pastFirstPeriod->fresh()?->isCancelled());

        $this->actingAs($owner)->post(route('leases.cancel', $inFirstPeriod))->assertSessionHasNoErrors();
        $this->assertTrue($inFirstPeriod->fresh()?->isCancelled());
    }

    public function test_managers_need_leases_manage_and_charges_manage(): void
    {
        $lease = $this->createLease();
        $leasesOnly = $this->createManager($this->landlord, ManagerScope::All, [LandlordPermission::TenantsView, LandlordPermission::LeasesManage])->manager;
        $chargesOnly = $this->createManager($this->landlord, ManagerScope::All, [LandlordPermission::TenantsView, LandlordPermission::ChargesManage])->manager;
        $both = $this->createManager($this->landlord, ManagerScope::All, [LandlordPermission::TenantsView, LandlordPermission::LeasesManage, LandlordPermission::ChargesManage])->manager;

        $this->actingAs($leasesOnly)->post(route('leases.cancel', $lease))->assertForbidden();
        $this->actingAs($chargesOnly)->post(route('leases.cancel', $lease))->assertForbidden();
        $this->assertFalse($lease->fresh()?->isCancelled());

        $this->actingAs($both)->post(route('leases.cancel', $lease))->assertSessionHasNoErrors();
        $this->assertSame($both->id, AuditLog::query()->where('action', 'lease.cancelled')->firstOrFail()->actor_user_id);
    }

    public function test_a_cancelled_lease_reads_cancelled_everywhere(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::Tenant->value);
        $user->switchRole(Role::Tenant);
        $this->tenant->forceFill(['user_id' => $user->id])->save();
        $lease = $this->createLease();

        $this->actingAs($this->landlord->owner)->post(route('leases.cancel', $lease))->assertSessionHasNoErrors();

        $this->actingAs($this->landlord->owner)->get(route('leases.show', $lease))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('lease.cancelled', true)
                ->where('lease.status_label', 'Cancelled')
                ->where('can.cancel', false));
        $this->actingAs($this->landlord->owner)->get(route('tenants.show', $this->tenant))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('leases.0.cancelled', true)
                ->where('leases.0.status_label', 'Cancelled'));
        $this->actingAs($user)->get(route('tenant.homes'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('homes.0.cancelled', true)
                ->where('homes.0.status_label', 'Cancelled'));
        $this->actingAs($user)->get(route('tenant.leases.show', $lease))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('home.cancelled', true)
                ->where('home.status_label', 'Cancelled'));
    }

    public function test_a_backdated_lease_added_today_can_be_cancelled(): void
    {
        $lease = $this->createBackdatedLease();
        $this->assertSame(2, Invoice::query()->where('lease_id', $lease->id)->count());

        $this->actingAs($this->landlord->owner)->get(route('leases.show', $lease))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.cancel', true));
        $this->actingAs($this->landlord->owner)->post(route('leases.cancel', $lease))->assertSessionHasNoErrors();

        $this->assertTrue($lease->fresh()?->isCancelled());
        $this->assertSame(0, Invoice::query()->where('lease_id', $lease->id)->where('status', '!=', InvoiceStatus::Void->value)->count());
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_a_backdated_lease_can_be_cancelled_for_7_days_after_it_was_added(): void
    {
        $lease = $this->createBackdatedLease();

        // Added 2027-01-15 Lagos time; the last day to cancel is 2027-01-22.
        $this->travelTo(Carbon::parse('2027-01-22 23:30:00', 'Africa/Lagos'));
        $this->actingAs($this->landlord->owner)->get(route('leases.show', $lease))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.cancel', true));

        $this->travelTo(Carbon::parse('2027-01-23 00:30:00', 'Africa/Lagos'));
        $this->actingAs($this->landlord->owner)->get(route('leases.show', $lease))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.cancel', false));
        $this->actingAs($this->landlord->owner)->post(route('leases.cancel', $lease))
            ->assertSessionHasErrors(['lease' => self::OUTSIDE_WINDOW]);
        $this->assertFalse($lease->fresh()?->isCancelled());
    }

    /**
     * An annual lease that started two years ago, onboarded today with billing from the current period.
     */
    private function createBackdatedLease(): Lease
    {
        $this->actingAs($this->landlord->owner)->post(route('leases.store'), [
            'unit_id' => $this->unit->id, 'tenant_id' => $this->tenant->id, 'starts_on' => '2025-02-01',
            'ends_on' => '2028-01-31', 'period' => 'annual', 'rent' => '1,000,000', 'billing_start' => 'current_period',
        ])->assertSessionHasNoErrors();

        return Lease::query()->where('unit_id', $this->unit->id)->latest('id')->firstOrFail();
    }
}
