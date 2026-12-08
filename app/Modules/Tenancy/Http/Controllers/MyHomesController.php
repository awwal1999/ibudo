<?php

namespace App\Modules\Tenancy\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Read-only list of the signed-in tenant's tenancies across all landlords.
 */
class MyHomesController extends Controller
{
    public function __invoke(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        $homes = Lease::query()
            ->whereIn('leases.tenant_id', Tenant::query()->select('tenants.id')->where('tenants.user_id', $user->id))
            ->with(['tenant.landlord', 'unit.property'])
            ->orderByRaw("case leases.status when 'active' then 0 when 'upcoming' then 1 else 2 end")
            ->orderByDesc('leases.starts_on')
            ->get()
            ->map(fn (Lease $lease) => [
                'lease_id' => $lease->id,
                'landlord_name' => $lease->tenant->landlord->display_name,
                'property_name' => $lease->unit->property->name,
                'property_address' => $lease->unit->property->address,
                'unit_label' => $lease->unit->label,
                'starts_on' => $lease->starts_on->toDateString(),
                'ends_on' => $lease->lastDay()->toDateString(),
                'rent' => $lease->rent,
                'period_label' => $lease->period->label(),
                'status' => $lease->status->value,
                'status_label' => $lease->statusLabel(),
                'cancelled' => $lease->isCancelled(),
            ]);

        return Inertia::render('tenant/homes', ['homes' => $homes]);
    }
}
