<?php

namespace Tests\Feature\Tenancy;

use App\Models\User;
use App\Modules\Admin\Models\AuditLog;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\ManagerScope;
use App\Modules\Portfolio\Models\Landlord;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Enums\LateFeeType;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\CreatesLandlords;
use Tests\Concerns\CreatesManagers;
use Tests\TestCase;

class LateFeeSettingsTest extends TestCase
{
    use CreatesLandlords, CreatesManagers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-15 10:00:00', 'Africa/Lagos'));
    }

    /**
     * @return array{Landlord, Unit, Tenant}
     */
    private function portfolio(): array
    {
        $landlord = $this->createLandlord();
        $unit = Unit::factory()->for(Property::factory()->for($landlord))->create();

        return [$landlord, $unit, Tenant::factory()->for($landlord)->create()];
    }

    /**
     * An upcoming lease, so no billing choice is needed.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(Unit $unit, Tenant $tenant, array $overrides = []): array
    {
        return array_merge([
            'unit_id' => $unit->id,
            'tenant_id' => $tenant->id,
            'starts_on' => '2027-02-01',
            'ends_on' => '2028-01-31',
            'period' => 'monthly',
            'rent' => '100,000',
        ], $overrides);
    }

    /**
     * @param  list<LandlordPermission>  $permissions
     * @param  list<Property>  $properties
     */
    private function manager(Landlord $landlord, array $permissions, array $properties = []): User
    {
        $scope = $properties === [] ? ManagerScope::All : ManagerScope::Selected;

        return $this->createManager($landlord, $scope, $permissions, $properties)->manager;
    }

    private function lease(Landlord $landlord, ?Property $property = null): Lease
    {
        $property ??= Property::factory()->for($landlord)->create();

        return Lease::factory()->for(Unit::factory()->for($property))->create();
    }

    public function test_a_lease_has_no_late_fee_unless_one_is_set(): void
    {
        [$landlord, $unit, $tenant] = $this->portfolio();

        $this->actingAs($landlord->owner)->post(route('leases.store'), $this->payload($unit, $tenant))->assertSessionHasNoErrors();

        $lease = Lease::query()->firstOrFail();
        $this->assertSame(LateFeeType::None, $lease->late_fee_type);
        $this->assertNull($lease->late_fee_value);
        $this->assertSame(0, $lease->late_fee_grace_days);
        $this->assertFalse($lease->late_fee_recurring);
        $this->assertFalse($lease->lateFee()->isOn());
    }

    // jsonb does not keep key order, so audit payloads are compared with assertEquals.
    public function test_a_flat_late_fee_is_set_when_creating_a_lease_and_audited(): void
    {
        [$landlord, $unit, $tenant] = $this->portfolio();
        $manager = $this->manager($landlord, [LandlordPermission::TenantsView, LandlordPermission::LeasesManage, LandlordPermission::ChargesManage]);

        $this->actingAs($manager)->post(route('leases.store'), $this->payload($unit, $tenant, [
            'late_fee_type' => 'flat',
            'late_fee_amount' => '5,000',
            'late_fee_grace_days' => '3',
            'late_fee_recurring' => '1',
        ]))->assertSessionHasNoErrors();

        $lease = Lease::query()->firstOrFail();
        $this->assertSame(LateFeeType::Flat, $lease->late_fee_type);
        $this->assertSame(500_000, $lease->late_fee_value);
        $this->assertSame(3, $lease->late_fee_grace_days);
        $this->assertTrue($lease->late_fee_recurring);
        $log = AuditLog::query()->where('action', 'lease.created')->firstOrFail();
        $this->assertEquals(['type' => 'flat', 'value' => 500_000, 'grace_days' => 3, 'recurring' => true], $log->after['late_fee'] ?? null);
    }

    public function test_a_percentage_is_stored_as_basis_points(): void
    {
        [$landlord, $unit, $tenant] = $this->portfolio();

        $this->actingAs($landlord->owner)->post(route('leases.store'), $this->payload($unit, $tenant, [
            'late_fee_type' => 'percent',
            'late_fee_percent' => '5.25',
        ]))->assertSessionHasNoErrors();

        $lease = Lease::query()->firstOrFail();
        $this->assertSame(LateFeeType::Percent, $lease->late_fee_type);
        $this->assertSame(525, $lease->late_fee_value);
        // Owners skip ManagerAudit, but a late fee set at creation is still a recorded money setting.
        $log = AuditLog::query()->where('action', 'lease.late_fee_changed')->firstOrFail();
        $this->assertSame($landlord->owner->id, $log->actor_user_id);
        $this->assertEquals(['type' => 'percent', 'value' => 525, 'grace_days' => 0, 'recurring' => false], $log->after);
    }

    public function test_invalid_late_fee_input_is_rejected(): void
    {
        [$landlord, $unit, $tenant] = $this->portfolio();
        $cases = [
            [['late_fee_type' => 'flat'], 'late_fee_amount', 'Enter the late fee amount.'],
            [['late_fee_type' => 'flat', 'late_fee_amount' => '0'], 'late_fee_amount', 'Late fee must be more than zero.'],
            [['late_fee_type' => 'percent'], 'late_fee_percent', 'Enter the late fee percentage.'],
            [['late_fee_type' => 'percent', 'late_fee_percent' => '100.01'], 'late_fee_percent', 'The percentage must be more than 0 and at most 100.'],
            [['late_fee_type' => 'percent', 'late_fee_percent' => '0'], 'late_fee_percent', 'The percentage must be more than 0 and at most 100.'],
            [['late_fee_type' => 'percent', 'late_fee_percent' => '5.255'], 'late_fee_percent', 'Enter a percentage with up to 2 decimals, e.g. 5 or 5.25.'],
            [['late_fee_type' => 'flat', 'late_fee_amount' => '5,000', 'late_fee_grace_days' => '61'], 'late_fee_grace_days', 'Grace days can be at most 60.'],
        ];

        foreach ($cases as [$input, $field, $message]) {
            $this->actingAs($landlord->owner)->post(route('leases.store'), $this->payload($unit, $tenant, $input))
                ->assertSessionHasErrors([$field => $message]);
        }

        $this->actingAs($landlord->owner)->post(route('leases.store'), $this->payload($unit, $tenant, ['late_fee_type' => 'weekly']))
            ->assertSessionHasErrors('late_fee_type');
        $this->assertSame(0, Lease::count());
    }

    public function test_setting_a_late_fee_on_create_needs_charges_manage(): void
    {
        [$landlord, $unit, $tenant] = $this->portfolio();
        $manager = $this->manager($landlord, [LandlordPermission::TenantsView, LandlordPermission::LeasesManage]);

        $this->actingAs($manager)->get(route('leases.create'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('canSetLateFee', false)->has('lateFeeTypes', 3));
        $this->actingAs($landlord->owner)->get(route('leases.create'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('canSetLateFee', true)->where('lateFeeTypes.1.value', 'flat'));

        $this->actingAs($manager)->post(route('leases.store'), $this->payload($unit, $tenant, ['late_fee_type' => 'flat', 'late_fee_amount' => '5,000']))
            ->assertSessionHasErrors(['late_fee_type' => 'You need permission to manage charges to set a late fee.']);
        $this->assertSame(0, Lease::count());

        $this->actingAs($manager)->post(route('leases.store'), $this->payload($unit, $tenant, ['late_fee_type' => 'none']))
            ->assertSessionHasNoErrors();
        $this->assertSame(1, Lease::count());
    }

    public function test_owner_changes_the_late_fee_and_it_is_audited_once(): void
    {
        [$landlord] = $this->portfolio();
        $lease = $this->lease($landlord);
        $input = ['late_fee_type' => 'percent', 'late_fee_percent' => '5', 'late_fee_grace_days' => '0', 'late_fee_recurring' => '0'];

        $this->actingAs($landlord->owner)->put(route('leases.late-fee.update', $lease), $input)->assertSessionHasNoErrors();
        $this->actingAs($landlord->owner)->put(route('leases.late-fee.update', $lease), $input)->assertSessionHasNoErrors();

        $lease->refresh();
        $this->assertSame(LateFeeType::Percent, $lease->late_fee_type);
        $this->assertSame(500, $lease->late_fee_value);
        $logs = AuditLog::query()->where('action', 'lease.late_fee_changed')->get();
        $this->assertCount(1, $logs);
        $this->assertEquals(['type' => 'none', 'value' => null, 'grace_days' => 0, 'recurring' => false], $logs[0]->before);
        $this->assertEquals(['type' => 'percent', 'value' => 500, 'grace_days' => 0, 'recurring' => false], $logs[0]->after);
        $this->assertSame($landlord->owner->id, $logs[0]->actor_user_id);
        $this->assertSame($landlord->id, $logs[0]->landlord_id);
    }

    public function test_turning_the_late_fee_off_clears_amount_grace_and_repeat(): void
    {
        [$landlord] = $this->portfolio();
        $lease = $this->lease($landlord);
        $lease->forceFill(['late_fee_type' => LateFeeType::Flat, 'late_fee_value' => 500_000, 'late_fee_grace_days' => 5, 'late_fee_recurring' => true])->save();

        $this->actingAs($landlord->owner)->put(route('leases.late-fee.update', $lease), ['late_fee_type' => 'none', 'late_fee_grace_days' => '5'])
            ->assertSessionHasNoErrors();

        $lease->refresh();
        $this->assertSame(LateFeeType::None, $lease->late_fee_type);
        $this->assertNull($lease->late_fee_value);
        $this->assertSame(0, $lease->late_fee_grace_days);
        $this->assertFalse($lease->late_fee_recurring);
    }

    public function test_editing_needs_leases_manage_and_charges_manage_in_scope(): void
    {
        [$landlord] = $this->portfolio();
        $propertyA = Property::factory()->for($landlord)->create();
        $propertyB = Property::factory()->for($landlord)->create();
        $lease = $this->lease($landlord, $propertyA);
        $input = ['late_fee_type' => 'flat', 'late_fee_amount' => '1,000'];
        $both = [LandlordPermission::TenantsView, LandlordPermission::LeasesManage, LandlordPermission::ChargesManage];

        foreach ([
            $this->manager($landlord, [LandlordPermission::TenantsView, LandlordPermission::LeasesManage]),
            $this->manager($landlord, [LandlordPermission::TenantsView, LandlordPermission::ChargesManage]),
            $this->manager($landlord, $both, [$propertyB]),
        ] as $denied) {
            $this->actingAs($denied)->put(route('leases.late-fee.update', $lease), $input)->assertForbidden();
        }

        $this->actingAs($this->manager($landlord, $both, [$propertyA]))->put(route('leases.late-fee.update', $lease), $input)
            ->assertSessionHasNoErrors();
        $this->assertSame(100_000, $lease->fresh()?->late_fee_value);
        $this->actingAs($this->createLandlord()->owner)->put(route('leases.late-fee.update', $lease), $input)->assertForbidden();
    }

    public function test_a_cancelled_lease_keeps_its_settings(): void
    {
        [$landlord] = $this->portfolio();
        $lease = $this->lease($landlord);
        $lease->forceFill(['terminated_on' => '2026-12-31', 'status' => 'ended'])->save();

        $this->actingAs($landlord->owner)->put(route('leases.late-fee.update', $lease), ['late_fee_type' => 'flat', 'late_fee_amount' => '1,000'])
            ->assertForbidden();
        $this->assertSame(LateFeeType::None, $lease->fresh()?->late_fee_type);
    }

    public function test_the_database_rejects_inconsistent_settings(): void
    {
        [$landlord] = $this->portfolio();
        $lease = $this->lease($landlord);
        $bad = [
            ['late_fee_type' => 'flat', 'late_fee_value' => null],
            ['late_fee_type' => 'none', 'late_fee_value' => 100],
            ['late_fee_type' => 'percent', 'late_fee_value' => 10_001],
            ['late_fee_type' => 'flat', 'late_fee_value' => 0],
            ['late_fee_type' => 'weekly', 'late_fee_value' => 100],
            ['late_fee_grace_days' => 61],
        ];

        foreach ($bad as $values) {
            try {
                // A savepoint per attempt so one rejected statement does not abort the test transaction.
                DB::transaction(fn () => DB::table('leases')->where('id', $lease->id)->update($values));
                $this->fail('Accepted '.json_encode($values));
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
