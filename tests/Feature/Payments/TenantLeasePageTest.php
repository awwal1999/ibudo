<?php

namespace Tests\Feature\Payments;

use App\Models\User;
use App\Modules\Billing\Actions\GenerateInvoices;
use App\Modules\Billing\Actions\ProcessOverdueInvoices;
use App\Modules\Identity\Enums\Role;
use App\Modules\Payments\Actions\RecordOfflinePayment;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Actions\UpdateLateFee;
use App\Modules\Tenancy\Data\LateFeeSettings;
use App\Modules\Tenancy\Enums\LateFeeType;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\CreatesLandlords;
use Tests\TestCase;

class TenantLeasePageTest extends TestCase
{
    use CreatesLandlords, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-15 10:00:00', 'Africa/Lagos'));
    }

    private function tenantUser(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::Tenant->value);
        $user->switchRole(Role::Tenant);

        return $user;
    }

    /**
     * @return array{User, Lease}
     */
    private function linkedLease(): array
    {
        $user = $this->tenantUser();
        $landlord = $this->createLandlord();
        $tenant = Tenant::factory()->for($landlord)->create(['user_id' => $user->id]);
        $lease = Lease::factory()
            ->for(Unit::factory()->for(Property::factory()->for($landlord)->create(['name' => 'Palm Court'])))
            ->for($tenant)
            ->create();

        return [$user, $lease];
    }

    public function test_tenant_sees_balance_invoices_and_payments_of_their_lease(): void
    {
        [$user, $lease] = $this->linkedLease();
        app(GenerateInvoices::class)->handle($lease);
        app(RecordOfflinePayment::class)->handle($lease, Money::of(20_000_000, 'NGN'), CarbonImmutable::parse('2027-01-10'), 'Internal note', null, $lease->tenant->landlord->owner);

        $this->actingAs($user)->get(route('tenant.leases.show', $lease))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('tenant/lease')
                ->where('home.lease_id', $lease->id)
                ->where('home.property_name', 'Palm Court')
                ->where('account.balance.amount', 100_000_000)
                ->has('invoices', 1)
                ->where('invoices.0.can_void', false)
                ->has('payments', 1)
                ->where('payments.0.note', null)
                ->where('payments.0.recorded_by', null)
                ->where('payments.0.has_proof', false)
                ->where('payments.0.can_reverse', false));
    }

    public function test_other_users_and_roles_cannot_see_the_lease(): void
    {
        [, $lease] = $this->linkedLease();
        [$otherTenant] = $this->linkedLease();

        $this->actingAs($otherTenant)->get(route('tenant.leases.show', $lease))->assertNotFound();
        $this->actingAs($lease->tenant->landlord->owner)->get(route('tenant.leases.show', $lease))->assertForbidden();
    }

    public function test_an_early_last_day_shows_as_the_end_date_like_my_homes(): void
    {
        [$user, $lease] = $this->linkedLease();
        $lease->forceFill(['terminated_on' => '2027-03-31'])->save();

        $this->actingAs($user)->get(route('tenant.leases.show', $lease))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('home.ends_on', '2027-03-31')
                ->missing('home.terminated_on'));
        $this->actingAs($user)->get(route('tenant.homes'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('homes.0.ends_on', '2027-03-31'));
    }

    public function test_tenant_sees_overdue_invoices_late_fees_and_the_late_fee_rule(): void
    {
        [$user, $lease] = $this->linkedLease();
        app(UpdateLateFee::class)->handle($lease, new LateFeeSettings(LateFeeType::Percent, 525, 0, false));
        app(GenerateInvoices::class)->handle($lease);
        app(ProcessOverdueInvoices::class)->handle($lease);

        $this->actingAs($user)->get(route('tenant.leases.show', $lease))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('home.late_fee.type', 'percent')
                ->where('home.late_fee.percent', '5.25')
                ->where('invoices.0.status', 'overdue')
                ->where('invoices.0.lines.1.type', 'late_fee')
                ->where('invoices.0.lines.1.amount.amount', 6_300_000)
                ->where('invoices.0.lines.1.can_waive', false));
    }
}
