<?php

namespace Tests\Feature\Billing;

use App\Models\User;
use App\Modules\Billing\Actions\GenerateInvoices;
use App\Modules\Billing\Models\ChargeTemplate;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Payments\Models\Payment;
use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\ManagerScope;
use App\Modules\Portfolio\Models\Landlord;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Tests\Concerns\CreatesLandlords;
use Tests\Concerns\CreatesManagers;
use Tests\TestCase;

class BillingPolicyTest extends TestCase
{
    use CreatesLandlords, CreatesManagers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-15 10:00:00', 'Africa/Lagos'));
    }

    /**
     * @return array{Landlord, Property, Lease, Lease}
     */
    private function portfolio(): array
    {
        $landlord = $this->createLandlord();
        $propertyA = Property::factory()->for($landlord)->create();
        $propertyB = Property::factory()->for($landlord)->create();
        $leaseA = Lease::factory()->for(Unit::factory()->for($propertyA))->create();
        $leaseB = Lease::factory()->for(Unit::factory()->for($propertyB))->create();

        return [$landlord, $propertyA, $leaseA, $leaseB];
    }

    private function allows(User $user, Landlord $landlord, string $ability, mixed $arguments): bool
    {
        app(CurrentLandlord::class)->set($landlord);
        app(LandlordAccess::class)->flush();

        return Gate::forUser($user)->allows($ability, $arguments);
    }

    private function invoice(Lease $lease): Invoice
    {
        app(GenerateInvoices::class)->handle($lease);

        return Invoice::query()->where('lease_id', $lease->id)->firstOrFail();
    }

    public function test_owner_manages_charges_on_every_lease(): void
    {
        [$landlord, , $leaseA, $leaseB] = $this->portfolio();
        $template = ChargeTemplate::newFor($leaseB, 'Service', Money::of(100, 'NGN'));

        $this->assertTrue($this->allows($landlord->owner, $landlord, 'create', [ChargeTemplate::class, $leaseA]));
        $this->assertTrue($this->allows($landlord->owner, $landlord, 'update', $template));
        $this->assertTrue($this->allows($landlord->owner, $landlord, 'delete', $template));
        $this->assertTrue($this->allows($landlord->owner, $landlord, 'create', [Invoice::class, $leaseB]));
        $this->assertTrue($this->allows($landlord->owner, $landlord, 'voidInvoice', $this->invoice($leaseA)));
        $this->assertTrue($this->allows($landlord->owner, $landlord, 'view', $leaseA));
    }

    public function test_selected_manager_needs_charges_manage_tenants_view_and_scope(): void
    {
        [$landlord, $propertyA, $leaseA, $leaseB] = $this->portfolio();
        $full = $this->createManager($landlord, ManagerScope::Selected, [LandlordPermission::TenantsView, LandlordPermission::ChargesManage], [$propertyA])->manager;
        $noView = $this->createManager($landlord, ManagerScope::Selected, [LandlordPermission::ChargesManage], [$propertyA])->manager;
        $viewOnly = $this->createManager($landlord, ManagerScope::Selected, [LandlordPermission::TenantsView], [$propertyA])->manager;
        $invoiceA = $this->invoice($leaseA);
        $invoiceB = $this->invoice($leaseB);
        $templateA = ChargeTemplate::newFor($leaseA, 'Service', Money::of(100, 'NGN'));

        $this->assertTrue($this->allows($full, $landlord, 'create', [ChargeTemplate::class, $leaseA]));
        $this->assertTrue($this->allows($full, $landlord, 'update', $templateA));
        $this->assertTrue($this->allows($full, $landlord, 'create', [Invoice::class, $leaseA]));
        $this->assertTrue($this->allows($full, $landlord, 'voidInvoice', $invoiceA));
        $this->assertTrue($this->allows($full, $landlord, 'view', $leaseA));
        $this->assertFalse($this->allows($full, $landlord, 'create', [ChargeTemplate::class, $leaseB]));
        $this->assertFalse($this->allows($full, $landlord, 'voidInvoice', $invoiceB));
        $this->assertFalse($this->allows($full, $landlord, 'view', $leaseB));

        $this->assertFalse($this->allows($noView, $landlord, 'create', [Invoice::class, $leaseA]));
        $this->assertFalse($this->allows($noView, $landlord, 'view', $leaseA));
        $this->assertFalse($this->allows($viewOnly, $landlord, 'create', [Invoice::class, $leaseA]));
        $this->assertFalse($this->allows($viewOnly, $landlord, 'delete', $templateA));
        $this->assertTrue($this->allows($viewOnly, $landlord, 'view', $leaseA));
    }

    public function test_another_landlord_is_denied(): void
    {
        [, , $leaseA] = $this->portfolio();
        $other = $this->createLandlord();

        $this->assertFalse($this->allows($other->owner, $other, 'create', [Invoice::class, $leaseA]));
        $this->assertFalse($this->allows($other->owner, $other, 'view', $leaseA));
    }

    public function test_cancelled_lease_takes_no_new_charges(): void
    {
        [$landlord, , $leaseA] = $this->portfolio();
        $leaseA->forceFill(['terminated_on' => $leaseA->starts_on->subDay()])->save();
        $leaseA = $leaseA->fresh();

        $this->assertTrue($leaseA->isCancelled());
        $this->assertFalse($this->allows($landlord->owner, $landlord, 'create', [ChargeTemplate::class, $leaseA]));
        $this->assertFalse($this->allows($landlord->owner, $landlord, 'create', [Invoice::class, $leaseA]));
        $this->assertFalse($this->allows($landlord->owner, $landlord, 'create', [Payment::class, $leaseA]));
    }

    public function test_tenant_user_is_denied(): void
    {
        [$landlord, , $leaseA] = $this->portfolio();
        $tenantUser = User::factory()->create();
        $leaseA->tenant->update(['user_id' => $tenantUser->id]);
        $leaseA = $leaseA->fresh();

        $this->assertFalse($this->allows($tenantUser, $landlord, 'view', $leaseA));
        $this->assertFalse($this->allows($tenantUser, $landlord, 'create', [Payment::class, $leaseA]));
        $this->assertFalse($this->allows($tenantUser, $landlord, 'create', [Invoice::class, $leaseA]));
        $this->assertFalse($this->allows($tenantUser, $landlord, 'create', [ChargeTemplate::class, $leaseA]));
    }

    public function test_out_of_scope_and_foreign_records_are_denied(): void
    {
        [$landlord, $propertyA, $leaseA, $leaseB] = $this->portfolio();
        $manager = $this->createManager($landlord, ManagerScope::Selected, [LandlordPermission::TenantsView, LandlordPermission::ChargesManage], [$propertyA])->manager;
        $templateB = ChargeTemplate::newFor($leaseB, 'Service', Money::of(100, 'NGN'));
        $other = $this->createLandlord();
        $foreignLease = Lease::factory()->for(Unit::factory()->for(Property::factory()->for($other)))->create();
        $foreignTemplate = ChargeTemplate::newFor($foreignLease, 'Service', Money::of(100, 'NGN'));
        $foreignInvoice = $this->invoice($foreignLease);

        $this->assertFalse($this->allows($manager, $landlord, 'update', $templateB));
        $this->assertFalse($this->allows($manager, $landlord, 'delete', $templateB));
        $this->assertFalse($this->allows($other->owner, $other, 'update', $templateB));
        $this->assertFalse($this->allows($other->owner, $other, 'delete', $templateB));
        $this->assertFalse($this->allows($landlord->owner, $landlord, 'update', $foreignTemplate));
        $this->assertFalse($this->allows($landlord->owner, $landlord, 'delete', $foreignTemplate));
        $this->assertFalse($this->allows($landlord->owner, $landlord, 'voidInvoice', $foreignInvoice));
    }
}
