<?php

namespace Tests\Feature\Payments;

use App\Modules\Billing\Actions\GenerateInvoices;
use App\Modules\Billing\Actions\ProcessOverdueInvoices;
use App\Modules\Payments\Actions\CancelLease;
use App\Modules\Payments\Actions\RecordOfflinePayment;
use App\Modules\Payments\Actions\ReversePayment;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\TenantPaymentEvent;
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

class TenantPaymentHistoryTest extends TestCase
{
    use CreatesLandlords, CreatesManagers, RefreshDatabase;

    private Landlord $landlord;

    private Tenant $tenant;

    private Property $home;

    protected function setUp(): void
    {
        parent::setUp();

        // Mar 10: January, February and March are issued (lead time 0).
        $this->travelTo(Carbon::parse('2027-03-10 10:00:00', 'Africa/Lagos'));
        $this->landlord = $this->createLandlord();
        $this->landlord->forceFill(['invoice_lead_days' => 0])->save();
        $this->tenant = Tenant::factory()->for($this->landlord)->create();
        $this->home = Property::factory()->for($this->landlord)->create(['name' => 'Palm Court']);
    }

    private function lease(Property $property, string $startsOn): Lease
    {
        $lease = Lease::factory()->for(Unit::factory()->for($property)->create(['label' => 'Flat 1']))->for($this->tenant)->create([
            'starts_on' => $startsOn,
            'ends_on' => '2027-12-31',
            'period' => LeasePeriod::Monthly,
            'rent' => Money::of(10_000_000, 'NGN'),
        ]);
        app(GenerateInvoices::class)->handle($lease);

        return $lease;
    }

    private function pay(Lease $lease, int $amount, string $paidOn): Payment
    {
        return app(RecordOfflinePayment::class)->handle($lease, Money::of($amount, 'NGN'), CarbonImmutable::parse($paidOn), null, null, $this->landlord->owner);
    }

    public function test_owner_sees_counts_average_days_late_and_recent_events(): void
    {
        $lease = $this->lease($this->home, '2027-01-01');
        $this->pay($lease, 10_000_000, '2027-01-05'); // January: late, 4 days
        $this->pay($lease, 10_000_000, '2027-02-01'); // February: on time
        $bounced = $this->pay($lease, 10_000_000, '2027-03-09'); // March: late, 8 days, then reversed
        app(ReversePayment::class)->handle($bounced, 'Bounced', $this->landlord->owner); // March overdue again: event
        $this->pay($lease, 4_000_000, '2027-03-10'); // March: part payment
        app(ProcessOverdueInvoices::class)->handle($lease); // March already has its overdue event

        $this->actingAs($this->landlord->owner)->get(route('tenants.show', $this->tenant))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('payment_history.on_time', 1)
                ->where('payment_history.late', 1)
                ->where('payment_history.average_days_late', '4.0')
                ->has('payment_history.events', 4)
                ->where('payment_history.events.0.kind', 'partial')
                ->where('payment_history.events.0.amount.amount', 4_000_000)
                ->where('payment_history.events.0.property_name', 'Palm Court')
                ->where('payment_history.events.0.unit_label', 'Flat 1')
                ->where('payment_history.events.1.kind', 'overdue')
                ->where('payment_history.events.1.kind_label', 'Overdue')
                ->where('payment_history.events.1.amount.amount', 10_000_000)
                ->where('payment_history.events.2.kind', 'on_time')
                ->where('payment_history.events.3.kind', 'late')
                ->where('payment_history.events.3.days_late', 4));
    }

    public function test_history_needs_payments_view_and_follows_property_scope(): void
    {
        $other = Property::factory()->for($this->landlord)->create();
        $visible = $this->lease($this->home, '2027-01-01');
        $hidden = $this->lease($other, '2027-01-01');
        $this->pay($visible, 10_000_000, '2027-01-01');
        $this->pay($hidden, 10_000_000, '2027-01-20');
        $noPayments = $this->createManager($this->landlord, ManagerScope::All, [LandlordPermission::TenantsView])->manager;
        $scoped = $this->createManager($this->landlord, ManagerScope::Selected, [LandlordPermission::TenantsView, LandlordPermission::PaymentsView], [$this->home])->manager;

        $this->actingAs($noPayments)->get(route('tenants.show', $this->tenant))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('payment_history', null));

        $this->actingAs($scoped)->get(route('tenants.show', $this->tenant))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('payment_history.on_time', 1)
                ->where('payment_history.late', 0)
                ->where('payment_history.average_days_late', null)
                ->has('payment_history.events', 1)
                ->where('payment_history.events.0.lease_id', $visible->id));
    }

    public function test_a_cancelled_lease_leaves_no_overdue_events_in_the_history(): void
    {
        // Backdated lease entered by mistake: the nightly run records overdue events, then it is cancelled.
        $lease = $this->lease($this->home, '2027-01-01');
        app(ProcessOverdueInvoices::class)->handle($lease);
        $this->assertGreaterThan(0, TenantPaymentEvent::query()->where('lease_id', $lease->id)->count());

        app(CancelLease::class)->handle($lease, $this->landlord->owner);

        $this->actingAs($this->landlord->owner)->get(route('tenants.show', $this->tenant))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('payment_history.on_time', 0)
                ->where('payment_history.late', 0)
                ->has('payment_history.events', 0));
    }
}
