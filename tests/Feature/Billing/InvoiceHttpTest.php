<?php

namespace Tests\Feature\Billing;

use App\Modules\Admin\Models\AuditLog;
use App\Modules\Billing\Actions\GenerateInvoices;
use App\Modules\Billing\Enums\InvoiceKind;
use App\Modules\Billing\Enums\InvoiceStatus;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Payments\Actions\RecordOfflinePayment;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\ManagerScope;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesLandlords;
use Tests\Concerns\CreatesManagers;
use Tests\TestCase;

class InvoiceHttpTest extends TestCase
{
    use CreatesLandlords, CreatesManagers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-15 10:00:00', 'Africa/Lagos'));
    }

    private function lease(): Lease
    {
        $landlord = $this->createLandlord();

        return Lease::factory()->for(Unit::factory()->for(Property::factory()->for($landlord)))->create();
    }

    public function test_owner_adds_a_one_off_charge(): void
    {
        $lease = $this->lease();
        $owner = $lease->tenant->landlord->owner;

        $this->actingAs($owner)->post(route('invoices.store', $lease), ['name' => 'Repair', 'amount' => '2,500', 'due_on' => '2027-02-01', 'idempotency_key' => (string) Str::uuid()])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($owner)->post(route('invoices.store', $lease), ['name' => 'Key', 'amount' => '1,000', 'idempotency_key' => (string) Str::uuid()])
            ->assertSessionHasNoErrors();

        $repair = Invoice::query()->where('due_on', '2027-02-01')->firstOrFail();
        $this->assertSame(InvoiceKind::OneOff, $repair->kind);
        $this->assertSame(250000, $repair->total->amount);
        $this->assertTrue(Invoice::query()->where('due_on', '2027-01-15')->exists());
        $this->assertSame(2, AuditLog::query()->where('action', 'invoice.one_off_created')->count());

        $this->actingAs($owner)->post(route('invoices.store', $lease), ['name' => 'Bad', 'amount' => 'abc', 'due_on' => 'tomorrow'])
            ->assertSessionHasErrors(['amount', 'due_on', 'idempotency_key']);
    }

    public function test_double_submit_with_the_same_key_adds_one_charge(): void
    {
        $lease = $this->lease();
        $owner = $lease->tenant->landlord->owner;
        $payload = ['name' => 'Repair', 'amount' => '2,500', 'idempotency_key' => (string) Str::uuid()];

        $this->actingAs($owner)->post(route('invoices.store', $lease), $payload)->assertSessionHasNoErrors();
        $this->actingAs($owner)->post(route('invoices.store', $lease), $payload)->assertSessionHasNoErrors();

        $this->assertSame(1, Invoice::query()->where('kind', InvoiceKind::OneOff->value)->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'invoice.one_off_created')->count());

        $other = Lease::factory()->for(Unit::factory()->for(Property::factory()->for($lease->tenant->landlord)))->create();
        $this->actingAs($owner)->post(route('invoices.store', $other), $payload)
            ->assertSessionHasErrors(['idempotency_key' => 'This form was already used for another lease. Reload the page and try again.']);
    }

    public function test_owner_voids_an_unpaid_invoice_but_not_a_paid_one(): void
    {
        $lease = $this->lease();
        $owner = $lease->tenant->landlord->owner;
        app(GenerateInvoices::class)->handle($lease);
        $rent = Invoice::query()->firstOrFail();
        $this->actingAs($owner)->post(route('invoices.store', $lease), ['name' => 'Repair', 'amount' => '2,500', 'idempotency_key' => (string) Str::uuid()]);
        $repair = Invoice::query()->where('kind', InvoiceKind::OneOff->value)->firstOrFail();
        app(RecordOfflinePayment::class)->handle($lease, Money::of(100, 'NGN'), CarbonImmutable::parse('2027-01-15'), null, null, $owner);

        $this->actingAs($owner)->post(route('invoices.mark-void', $repair))->assertSessionHasNoErrors();
        $this->assertSame(InvoiceStatus::Void, $repair->fresh()?->status);
        $log = AuditLog::query()->where('action', 'invoice.voided')->firstOrFail();
        $this->assertSame(['status' => 'open'], $log->before);

        $this->actingAs($owner)->post(route('invoices.mark-void', $repair))
            ->assertSessionHasErrors(['invoice' => 'This invoice is already void.']);
        $this->actingAs($owner)->post(route('invoices.mark-void', $rent))
            ->assertSessionHasErrors(['invoice' => 'Only invoices with no payments applied can be voided. Reverse the payments first.']);
    }

    public function test_managers_need_charges_manage(): void
    {
        $lease = $this->lease();
        $landlord = $lease->tenant->landlord;
        app(GenerateInvoices::class)->handle($lease);
        $invoice = Invoice::query()->firstOrFail();
        $viewer = $this->createManager($landlord, ManagerScope::All, [LandlordPermission::TenantsView, LandlordPermission::PaymentsView])->manager;
        $charges = $this->createManager($landlord, ManagerScope::All, [LandlordPermission::TenantsView, LandlordPermission::ChargesManage])->manager;

        $this->actingAs($viewer)->post(route('invoices.store', $lease), ['amount' => 'x'])->assertForbidden();
        $this->actingAs($viewer)->post(route('invoices.mark-void', $invoice))->assertForbidden();
        $this->actingAs($charges)->post(route('invoices.mark-void', $invoice))->assertSessionHasNoErrors();

        $this->assertSame($charges->id, AuditLog::query()->where('action', 'invoice.voided')->firstOrFail()->actor_user_id);
    }

    public function test_another_landlords_owner_is_forbidden(): void
    {
        $lease = $this->lease();
        app(GenerateInvoices::class)->handle($lease);
        $invoice = Invoice::query()->firstOrFail();
        $stranger = $this->createLandlord()->owner;

        $this->actingAs($stranger)->post(route('invoices.store', $lease), ['name' => 'X', 'amount' => '1', 'idempotency_key' => (string) Str::uuid()])->assertForbidden();
        $this->actingAs($stranger)->post(route('invoices.mark-void', $invoice))->assertForbidden();

        $this->assertSame(InvoiceStatus::Overdue, $invoice->fresh()?->status);
        $this->assertSame(1, Invoice::query()->count());
    }

    /**
     * Cancel the lease in the database once the policy has allowed the write, so only the action's lock sees it.
     */
    private function cancelAfterAuthorization(Lease $lease): void
    {
        Gate::after(function () use ($lease): void {
            Lease::query()->whereKey($lease->id)->update(['terminated_on' => $lease->starts_on->subDay()->toDateString()]);
        });
    }

    public function test_a_lease_cancelled_after_authorization_is_a_form_error(): void
    {
        $lease = $this->lease();
        $this->cancelAfterAuthorization($lease);

        $this->actingAs($lease->tenant->landlord->owner)->post(route('invoices.store', $lease), [
            'name' => 'Repair', 'amount' => '1,000', 'idempotency_key' => (string) Str::uuid(),
        ])->assertRedirect()->assertSessionHasErrors(['lease' => 'This lease was cancelled.']);

        $this->assertSame(0, Invoice::query()->where('kind', InvoiceKind::OneOff)->count());
        $this->assertSame(0, AuditLog::query()->where('action', 'invoice.one_off_created')->count());
    }
}
