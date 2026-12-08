<?php

namespace Tests\Feature\Payments;

use App\Modules\Payments\Actions\RecordOfflinePayment;
use App\Modules\Payments\Actions\ReversePayment;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\ManagerScope;
use App\Modules\Portfolio\Models\Landlord;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\CreatesLandlords;
use Tests\Concerns\CreatesManagers;
use Tests\TestCase;

class PaymentListTest extends TestCase
{
    use CreatesLandlords, CreatesManagers, RefreshDatabase;

    private Landlord $landlord;

    private Property $propertyA;

    private Property $propertyB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-15 10:00:00', 'Africa/Lagos'));

        $this->landlord = $this->createLandlord();
        $this->propertyA = Property::factory()->for($this->landlord)->create(['name' => 'Alpha Court']);
        $this->propertyB = Property::factory()->for($this->landlord)->create(['name' => 'Beta House']);
        $leaseA = Lease::factory()->for(Unit::factory()->for($this->propertyA))->create();
        $leaseB = Lease::factory()->for(Unit::factory()->for($this->propertyB))->create();
        $owner = $this->landlord->owner;
        $record = app(RecordOfflinePayment::class);

        $record->handle($leaseA, Money::of(1000, 'NGN'), CarbonImmutable::parse('2027-01-05'), null, null, $owner);
        $reversed = $record->handle($leaseA, Money::of(2000, 'NGN'), CarbonImmutable::parse('2027-01-10'), null, null, $owner);
        $record->handle($leaseB, Money::of(3000, 'NGN'), CarbonImmutable::parse('2027-01-12'), '=HYPERLINK("http://x")', null, $owner);
        app(ReversePayment::class)->handle($reversed, 'Duplicate', $owner);

        // Another landlord's payment must never show up.
        $foreign = Lease::factory()->create();
        $record->handle($foreign, Money::of(9999, 'NGN'), CarbonImmutable::parse('2027-01-11'), null, null, $foreign->tenant->landlord->owner);
    }

    public function test_owner_lists_and_filters_payments(): void
    {
        $owner = $this->landlord->owner;

        $this->actingAs($owner)->get(route('payments.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('payments/index')
                ->where('payments.total', 3)
                ->where('payments.data.0.paid_on', '2027-01-12')
                ->where('payments.data.0.property_name', 'Beta House')
                ->has('properties', 2)
                ->has('statuses', 2));

        $this->actingAs($owner)->get(route('payments.index', ['property_id' => $this->propertyA->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('payments.total', 2)
                ->where('filters.property_id', $this->propertyA->id));
        $this->actingAs($owner)->get(route('payments.index', ['from' => '2027-01-08']))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('payments.total', 2));
        $this->actingAs($owner)->get(route('payments.index', ['to' => '2027-01-08']))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('payments.total', 1));
        $this->actingAs($owner)->get(route('payments.index', ['status' => 'reversed']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('payments.total', 1)
                ->where('payments.data.0.reversal_reason', 'Duplicate'));
        $this->actingAs($owner)->get(route('payments.index', ['from' => 'nonsense', 'status' => 'bogus']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('payments.total', 3)
                ->where('filters.from', null)
                ->where('filters.status', null));
    }

    public function test_selected_manager_sees_only_scoped_payments(): void
    {
        $manager = $this->createManager($this->landlord, ManagerScope::Selected, [LandlordPermission::TenantsView, LandlordPermission::PaymentsView], [$this->propertyA])->manager;

        $this->actingAs($manager)->get(route('payments.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('payments.total', 2)->has('properties', 1));
        $this->actingAs($manager)->get(route('payments.index', ['property_id' => $this->propertyB->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('payments.total', 0));

        $csv = $this->actingAs($manager)->get(route('payments.csv'))->assertOk()->streamedContent();
        $this->assertStringContainsString('Alpha Court', $csv);
        $this->assertStringNotContainsString('Beta House', $csv);
    }

    public function test_payments_view_is_required(): void
    {
        $noPayments = $this->createManager($this->landlord, ManagerScope::All, [LandlordPermission::TenantsView])->manager;
        $noTenants = $this->createManager($this->landlord, ManagerScope::All, [LandlordPermission::PaymentsView])->manager;

        foreach ([$noPayments, $noTenants] as $manager) {
            $this->actingAs($manager)->get(route('payments.index'))->assertForbidden();
            $this->actingAs($manager)->get(route('payments.csv'))->assertForbidden();
        }
    }

    public function test_csv_export_respects_filters_and_neutralizes_formulas(): void
    {
        $response = $this->actingAs($this->landlord->owner)->get(route('payments.csv'))->assertOk();

        $this->assertStringContainsString('text/csv', (string) $response->headers->get('Content-Type'));
        $lines = array_values(array_filter(explode("\n", $response->streamedContent())));
        $this->assertCount(4, $lines);
        $this->assertStringStartsWith('"Paid on",Tenant,Property,Unit,Amount,"Net amount",Currency', $lines[0]);
        $this->assertStringContainsString(',30.00,30.00,NGN,', $lines[3]);
        $this->assertStringContainsString(',20.00,0.00,NGN,', $lines[2]);
        $this->assertStringContainsString("'=HYPERLINK", $lines[3]);
        $this->assertStringContainsString('2027-01-15 10:00:00', $lines[2]);

        $reversed = $this->actingAs($this->landlord->owner)->get(route('payments.csv', ['status' => 'reversed']))->streamedContent();
        $this->assertCount(2, array_filter(explode("\n", $reversed)));
        $this->assertStringContainsString('Duplicate', $reversed);
    }

    public function test_out_of_range_filter_dates_are_ignored(): void
    {
        $owner = $this->landlord->owner;

        $this->actingAs($owner)->get(route('payments.index', ['from' => '0000-01-01', 'to' => '0000-01-01']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('filters.from', null)
                ->where('filters.to', null)
                ->where('payments.total', 3));
        $this->actingAs($owner)->get(route('payments.csv', ['from' => '0000-01-01']))->assertOk();
    }

    public function test_date_filters_are_inclusive_of_boundaries(): void
    {
        $lease = Lease::factory()->for(Unit::factory()->for($this->propertyA))->create();
        $record = app(RecordOfflinePayment::class);
        $record->handle($lease, Money::of(111, 'NGN'), CarbonImmutable::parse('2027-02-01'), null, null, $this->landlord->owner);
        $record->handle($lease, Money::of(222, 'NGN'), CarbonImmutable::parse('2027-02-03'), null, null, $this->landlord->owner);
        $record->handle($lease, Money::of(333, 'NGN'), CarbonImmutable::parse('2027-02-02'), null, null, $this->landlord->owner);

        $this->actingAs($this->landlord->owner)->get(route('payments.index', ['from' => '2027-02-01', 'to' => '2027-02-03']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('payments.total', 3)
                ->where('payments.data.0.paid_on', '2027-02-03')
                ->where('payments.data.2.paid_on', '2027-02-01'));
    }

    public function test_list_paginates_at_25_and_keeps_filters(): void
    {
        $lease = Lease::factory()->for(Unit::factory()->for($this->propertyA))->create();
        $record = app(RecordOfflinePayment::class);

        for ($i = 1; $i <= 26; $i++) {
            $record->handle($lease, Money::of($i, 'NGN'), CarbonImmutable::parse('2027-03-01'), null, null, $this->landlord->owner);
        }

        $this->actingAs($this->landlord->owner)->get(route('payments.index', ['from' => '2027-03-01']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('payments.total', 26)
                ->has('payments.data', 25)
                ->where('payments.next_page_url', fn ($url) => str_contains((string) $url, 'from=2027-03-01') && str_contains((string) $url, 'page=2')));
    }
}
