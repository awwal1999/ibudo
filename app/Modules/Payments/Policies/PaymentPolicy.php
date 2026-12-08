<?php

namespace App\Modules\Payments\Policies;

use App\Models\User;
use App\Modules\Payments\Models\Payment;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Tenancy\Models\Lease;

/**
 * Payments show the tenant, so every ability also needs tenants.view.
 */
class PaymentPolicy
{
    public function __construct(private readonly LandlordAccess $access) {}

    public function viewAny(User $user): bool
    {
        $scope = $this->access->forUser($user);

        return $scope !== null
            && $scope->grants(LandlordPermission::TenantsView)
            && $scope->grants(LandlordPermission::PaymentsView);
    }

    public function view(User $user, Payment $payment): bool
    {
        return $this->onLease($user, $payment->lease, LandlordPermission::PaymentsView);
    }

    /**
     * A cancelled (zero-length) lease takes no payments.
     */
    public function create(User $user, Lease $lease): bool
    {
        return ! $lease->isCancelled() && $this->onLease($user, $lease, LandlordPermission::PaymentsRecordOffline);
    }

    public function reverse(User $user, Payment $payment): bool
    {
        return $this->onLease($user, $payment->lease, LandlordPermission::PaymentsRecordOffline);
    }

    private function onLease(User $user, Lease $lease, LandlordPermission $permission): bool
    {
        $propertyId = $lease->unit->property_id;

        return $this->access->allows($user, $lease->landlord_id, LandlordPermission::TenantsView, $propertyId)
            && $this->access->allows($user, $lease->landlord_id, $permission, $propertyId);
    }
}
