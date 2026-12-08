<?php

namespace Tests\Feature\Payments;

use App\Modules\Billing\Actions\CreateOneOffCharge;
use App\Modules\Billing\Actions\GenerateInvoices;
use App\Modules\Billing\Actions\VoidInvoice;
use App\Modules\Payments\Actions\RecordOfflinePayment;
use App\Modules\Payments\Actions\ReversePayment;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\ManagerScope;
use App\Modules\Portfolio\Models\Landlord;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\CreatesLandlords;
use Tests\Concerns\CreatesManagers;
use Tests\TestCase;

class CollectionsDashboardTest extends TestCase
{
    use CreatesLandlords, CreatesManagers, RefreshDatabase;

    private Landlord $landlord;

    private Property $palmCourt;

    private Lease $monthly;

    private Lease $annual;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-03-10 10:00:00', 'Africa/Lagos'));
        $this->landlord = $this->createLandlord();
        $this->landlord->forceFill(['invoice_lead_days' => 0])->save();
        $this->palmCourt = Property::factory()->for($this->landlord)->create(['name' => 'Palm Court']);
        $lekki = Property::factory()->for($this->landlord)->create(['name' => 'Lekki Gardens']);

        // Monthly ₦100,000 from Jan 1: Jan, Feb and Mar invoiced.
        $this->monthly = $this->lease($this->palmCourt, 'Flat 1', 'Ada', [
            'starts_on' => '2027-01-01', 'ends_on' => '2027-12-31', 'period' => LeasePeriod::Monthly, 'rent' => Money::of(10_000_000, 'NGN'),
        ]);
        // Yearly ₦1,200,000 from Feb 15: one invoice due Feb 15.
        $this->annual = $this->lease($lekki, 'B2', 'Bola', [
            'starts_on' => '2027-02-15', 'ends_on' => '2028-02-14', 'period' => LeasePeriod::Annual, 'rent' => Money::of(120_000_000, 'NGN'),
        ]);

        $owner = $this->landlord->owner;
        $pay = fn (int $amount, string $paidOn) => app(RecordOfflinePayment::class)->handle($this->monthly, Money::of($amount, 'NGN'), CarbonImmutable::parse($paidOn), null, null, $owner);
        $pay(15_000_000, '2027-02-05'); // January, half of February
        $pay(5_000_000, '2027-03-02'); // rest of February
        app(ReversePayment::class)->handle($pay(1_000_000, '2027-03-03'), 'Bounced', $owner); // not collected
        $charge = app(CreateOneOffCharge::class)->handle($this->monthly, 'Repair', Money::of(2_000_000, 'NGN'), CarbonImmutable::parse('2027-03-20'));
        app(VoidInvoice::class)->handle($charge, $owner); // not expected

        // Another landlord's money never shows.
        $stranger = $this->createLandlord();
        $stranger->forceFill(['invoice_lead_days' => 0])->save();
        $this->lease(Property::factory()->for($stranger)->create(), 'X', 'Stranger', ['period' => LeasePeriod::Monthly, 'starts_on' => '2027-03-01', 'ends_on' => '2027-12-31']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function lease(Property $property, string $unit, string $tenant, array $attributes): Lease
    {
        $lease = Lease::factory()
            ->for(Unit::factory()->for($property)->create(['label' => $unit]))
            ->for(Tenant::factory()->for($property->landlord)->create(['name' => $tenant]))
            ->create($attributes);
        app(GenerateInvoices::class)->handle($lease);

        return $lease;
    }

    public function test_owner_sees_expected_vs_collected_and_the_overdue_list(): void
    {
        $this->actingAs($this->landlord->owner)->get(route('dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('landlord/dashboard')
                ->where('collections.month.label', 'March 2027')
                ->where('collections.month.expected.amount', 10_000_000)
                ->where('collections.month.collected.amount', 5_000_000)
                ->where('collections.year.label', '2027')
                ->where('collections.year.expected.amount', 150_000_000)
                ->where('collections.year.collected.amount', 20_000_000)
                ->where('collections.overdue_total.amount', 130_000_000)
                ->where('collections.overdue_leases', 2)
                ->has('collections.overdue', 2)
                ->where('collections.overdue.0.lease_id', $this->annual->id)
                ->where('collections.overdue.0.tenant_name', 'Bola')
                ->where('collections.overdue.0.property_name', 'Lekki Gardens')
                ->where('collections.overdue.0.unit_label', 'B2')
                ->where('collections.overdue.0.outstanding.amount', 120_000_000)
                ->where('collections.overdue.0.days_late', 23)
                ->where('collections.overdue.1.lease_id', $this->monthly->id)
                ->where('collections.overdue.1.days_late', 9)
                ->where('overview.vacant_units', 0));
    }

    public function test_managers_see_their_properties_only_and_need_payments_view(): void
    {
        $scoped = $this->createManager($this->landlord, ManagerScope::Selected, [LandlordPermission::TenantsView, LandlordPermission::PaymentsView], [$this->palmCourt])->manager;
        $noPayments = $this->createManager($this->landlord, ManagerScope::All, [LandlordPermission::TenantsView])->manager;

        $this->actingAs($scoped)->get(route('dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('collections.month.expected.amount', 10_000_000)
                ->where('collections.month.collected.amount', 5_000_000)
                ->where('collections.year.expected.amount', 30_000_000)
                ->where('collections.year.collected.amount', 20_000_000)
                ->where('collections.overdue_total.amount', 10_000_000)
                ->where('collections.overdue_leases', 1)
                ->has('collections.overdue', 1)
                ->where('collections.overdue.0.lease_id', $this->monthly->id));

        $this->actingAs($noPayments)->get(route('dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('landlord/dashboard')
                ->where('collections', null)
                ->has('overview'));
    }
}
