<?php

namespace Tests\Feature\Payments;

use App\Models\User;
use App\Modules\Payments\Actions\RecordOfflinePayment;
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
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\Concerns\CreatesLandlords;
use Tests\Concerns\CreatesManagers;
use Tests\TestCase;

class PaymentPolicyTest extends TestCase
{
    use CreatesLandlords, CreatesManagers, RefreshDatabase;

    private function allows(User $user, Landlord $landlord, string $ability, mixed $arguments): bool
    {
        app(CurrentLandlord::class)->set($landlord);
        app(LandlordAccess::class)->flush();

        return Gate::forUser($user)->allows($ability, $arguments);
    }

    private function payment(Lease $lease): Payment
    {
        return app(RecordOfflinePayment::class)->handle($lease, Money::of(1000, 'NGN'), CarbonImmutable::parse('2027-01-10'), null, null, $lease->tenant->landlord->owner);
    }

    public function test_payment_permissions_follow_scope_and_tenants_view(): void
    {
        $landlord = $this->createLandlord();
        $propertyA = Property::factory()->for($landlord)->create();
        $leaseA = Lease::factory()->for(Unit::factory()->for($propertyA))->create();
        $leaseB = Lease::factory()->for(Unit::factory()->for(Property::factory()->for($landlord)))->create();
        $paymentA = $this->payment($leaseA);
        $paymentB = $this->payment($leaseB);
        $recorder = $this->createManager($landlord, ManagerScope::Selected, [LandlordPermission::TenantsView, LandlordPermission::PaymentsRecordOffline], [$propertyA])->manager;
        $viewer = $this->createManager($landlord, ManagerScope::Selected, [LandlordPermission::TenantsView, LandlordPermission::PaymentsView], [$propertyA])->manager;
        $blind = $this->createManager($landlord, ManagerScope::All, [LandlordPermission::PaymentsView, LandlordPermission::PaymentsRecordOffline])->manager;

        foreach (['viewAny' => Payment::class, 'view' => $paymentB, 'reverse' => $paymentB] as $ability => $argument) {
            $this->assertTrue($this->allows($landlord->owner, $landlord, $ability, $argument), "owner {$ability}");
        }
        $this->assertTrue($this->allows($landlord->owner, $landlord, 'create', [Payment::class, $leaseB]));

        $this->assertTrue($this->allows($recorder, $landlord, 'create', [Payment::class, $leaseA]));
        $this->assertTrue($this->allows($recorder, $landlord, 'reverse', $paymentA));
        $this->assertFalse($this->allows($recorder, $landlord, 'create', [Payment::class, $leaseB]));
        $this->assertFalse($this->allows($recorder, $landlord, 'reverse', $paymentB));
        $this->assertFalse($this->allows($recorder, $landlord, 'viewAny', Payment::class));

        $this->assertTrue($this->allows($viewer, $landlord, 'viewAny', Payment::class));
        $this->assertTrue($this->allows($viewer, $landlord, 'view', $paymentA));
        $this->assertFalse($this->allows($viewer, $landlord, 'view', $paymentB));
        $this->assertFalse($this->allows($viewer, $landlord, 'reverse', $paymentA));

        $this->assertFalse($this->allows($blind, $landlord, 'viewAny', Payment::class));
        $this->assertFalse($this->allows($blind, $landlord, 'create', [Payment::class, $leaseA]));
        $this->assertFalse($this->allows($blind, $landlord, 'view', $paymentA));
        $this->assertFalse($this->allows($blind, $landlord, 'reverse', $paymentA));

        $other = $this->createLandlord();
        $this->assertFalse($this->allows($other->owner, $other, 'view', $paymentA));
        $this->assertFalse($this->allows($other->owner, $other, 'create', [Payment::class, $leaseA]));
        $this->assertFalse($this->allows($other->owner, $other, 'reverse', $paymentA));
    }
}
