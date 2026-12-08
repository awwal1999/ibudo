<?php

namespace Tests\Feature\Payments;

use App\Modules\Billing\Actions\CreateOneOffCharge;
use App\Modules\Billing\Actions\GenerateInvoices;
use App\Modules\Billing\Actions\ProcessOverdueInvoices;
use App\Modules\Billing\Models\ChargeTemplate;
use App\Modules\Billing\Models\InvoiceLine;
use App\Modules\Payments\Actions\RecordOfflinePayment;
use App\Modules\Payments\Actions\ReversePayment;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\ManagerScope;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Actions\UpdateLateFee;
use App\Modules\Tenancy\Data\LateFeeSettings;
use App\Modules\Tenancy\Enums\LateFeeType;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\CreatesLandlords;
use Tests\Concerns\CreatesManagers;
use Tests\TestCase;

class LeaseAccountPageTest extends TestCase
{
    use CreatesLandlords, CreatesManagers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-15 10:00:00', 'Africa/Lagos'));
    }

    public function test_owner_sees_balance_invoices_payments_and_dues(): void
    {
        $landlord = $this->createLandlord();
        $lease = Lease::factory()->for(Unit::factory()->for(Property::factory()->for($landlord)))->create();
        ChargeTemplate::newFor($lease, 'Service', Money::of(500000, 'NGN'));
        app(GenerateInvoices::class)->handle($lease);
        app(RecordOfflinePayment::class)->handle($lease, Money::of(20_000_000, 'NGN'), CarbonImmutable::parse('2027-01-10'), 'Cash', null, $landlord->owner);

        $this->actingAs($landlord->owner)->get(route('leases.show', $lease))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('leases/show')
                ->where('lease.id', $lease->id)
                ->where('lease.tenant.id', $lease->tenant_id)
                ->missing('lease.tenant.phone')
                ->where('account.balance.amount', 120_500_000 - 20_000_000)
                ->where('account.outstanding.amount', 100_500_000)
                ->where('account.credit.amount', 0)
                ->has('invoices', 1)
                ->has('invoices.0.lines', 2)
                ->where('invoices.0.status', 'overdue')
                ->where('invoices.0.can_void', false)
                ->has('payments', 1)
                ->where('payments.0.note', 'Cash')
                ->where('payments.0.can_reverse', true)
                ->where('payments.0.recorded_by', $landlord->owner->name)
                ->has('templates', 1)
                ->where('templates.0.amount_input', '5000.00')
                ->where('today', '2027-01-15')
                ->where('can.manage_charges', true)
                ->where('can.record_payment', true)
                ->where('can.view_payments', true));
    }

    public function test_manager_view_follows_permissions_and_scope(): void
    {
        $landlord = $this->createLandlord();
        $propertyA = Property::factory()->for($landlord)->create();
        $leaseA = Lease::factory()->for(Unit::factory()->for($propertyA))->create();
        $leaseB = Lease::factory()->for(Unit::factory()->for(Property::factory()->for($landlord)))->create();
        $viewer = $this->createManager($landlord, ManagerScope::Selected, [LandlordPermission::TenantsView], [$propertyA])->manager;
        $blind = $this->createManager($landlord, ManagerScope::All, [LandlordPermission::PaymentsView])->manager;

        $this->actingAs($viewer)->get(route('leases.show', $leaseA))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('payments', null)
                ->where('account', null)
                ->where('can.view_payments', false)
                ->where('can.record_payment', false)
                ->where('can.manage_charges', false));
        $this->actingAs($viewer)->get(route('leases.show', $leaseB))->assertForbidden();
        $this->actingAs($blind)->get(route('leases.show', $leaseA))->assertForbidden();
        $this->actingAs($this->createLandlord()->owner)->get(route('leases.show', $leaseA))->assertForbidden();
    }

    public function test_cancelled_lease_still_offers_reverse_and_void_but_no_new_money(): void
    {
        $landlord = $this->createLandlord();
        $lease = Lease::factory()->for(Unit::factory()->for(Property::factory()->for($landlord)))->create();
        app(GenerateInvoices::class)->handle($lease);
        $oneOff = app(CreateOneOffCharge::class)->handle($lease, 'Key', Money::of(10_000, 'NGN'), CarbonImmutable::parse('2099-01-01'));
        $reversed = app(RecordOfflinePayment::class)->handle($lease, Money::of(10_000, 'NGN'), CarbonImmutable::parse('2027-01-10'), null, null, $landlord->owner);
        app(ReversePayment::class)->handle($reversed, 'Typo', $landlord->owner);
        $kept = app(RecordOfflinePayment::class)->handle($lease, Money::of(10_000, 'NGN'), CarbonImmutable::parse('2027-01-11'), null, null, $landlord->owner);
        $lease->forceFill(['terminated_on' => $lease->starts_on->subDay()])->save();

        $props = $this->actingAs($landlord->owner)->get(route('leases.show', $lease))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertTrue($props['lease']['cancelled']);
        $this->assertFalse($props['can']['record_payment']);
        $this->assertFalse($props['can']['manage_charges']);
        $payments = collect($props['payments'])->keyBy('id');
        $this->assertTrue($payments[$kept->id]['can_reverse']);
        $this->assertFalse($payments[$reversed->id]['can_reverse']);
        $invoices = collect($props['invoices'])->keyBy('id');
        $this->assertTrue($invoices[$oneOff->id]['can_void']);
        $this->assertFalse($invoices->except($oneOff->id)->first()['can_void']);
    }

    public function test_property_page_links_occupied_units_to_their_lease(): void
    {
        $landlord = $this->createLandlord();
        $property = Property::factory()->for($landlord)->create();
        $lease = Lease::factory()->for(Unit::factory()->for($property))->create();
        $noTenants = $this->createManager($landlord, ManagerScope::All, [])->manager;

        $this->actingAs($landlord->owner)->get(route('properties.show', $property))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('units.0.lease_id', $lease->id));
        $this->actingAs($noTenants)->get(route('properties.show', $property))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('units.0.lease_id', null));
    }

    public function test_page_shows_overdue_status_late_fee_lines_and_settings(): void
    {
        $landlord = $this->createLandlord();
        $landlord->forceFill(['invoice_lead_days' => 0])->save();
        $lease = Lease::factory()->for(Unit::factory()->for(Property::factory()->for($landlord)))->create([
            'period' => LeasePeriod::Monthly,
            'rent' => Money::of(10_000_000, 'NGN'),
        ]);
        app(UpdateLateFee::class)->handle($lease, new LateFeeSettings(LateFeeType::Flat, 500_000, 3, true));
        app(GenerateInvoices::class)->handle($lease);
        app(ProcessOverdueInvoices::class)->handle($lease);
        $fee = InvoiceLine::query()->where('type', 'late_fee')->firstOrFail();
        $leasesOnly = $this->createManager($landlord, ManagerScope::All, [LandlordPermission::TenantsView, LandlordPermission::LeasesManage])->manager;

        $this->actingAs($landlord->owner)->get(route('leases.show', $lease))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('invoices.0.status', 'overdue')
                ->where('invoices.0.status_label', 'Overdue')
                ->has('invoices.0.lines', 2)
                ->where('invoices.0.lines.0.can_waive', false)
                ->where('invoices.0.lines.1.type', 'late_fee')
                ->where('invoices.0.lines.1.waived', false)
                ->where('invoices.0.lines.1.can_waive', true)
                ->where('lease.late_fee.type', 'flat')
                ->where('lease.late_fee.amount_input', '5000.00')
                ->where('lease.late_fee.grace_days', 3)
                ->where('lease.late_fee.recurring', true)
                ->has('late_fee_types', 3)
                ->where('can.manage_late_fee', true));

        $this->actingAs($leasesOnly)->get(route('leases.show', $lease))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('invoices.0.lines.1.can_waive', false)
                ->where('can.manage_late_fee', false));

        $this->actingAs($landlord->owner)->post(route('invoice-lines.waive', $fee))->assertSessionHasNoErrors();

        $this->actingAs($landlord->owner)->get(route('leases.show', $lease))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('invoices.0.lines.1.waived', true)
                ->where('invoices.0.lines.1.can_waive', false)
                ->where('invoices.0.total.amount', 10_000_000));
    }
}
