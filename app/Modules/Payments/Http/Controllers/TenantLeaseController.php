<?php

namespace App\Modules\Payments\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Presenters\AccountRows;
use App\Modules\Payments\Queries\LeaseAccountSummary;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Read-only lease account for the signed-in tenant. Scoped strictly by tenants.user_id; 404 otherwise.
 */
class TenantLeaseController extends Controller
{
    public function __invoke(Request $request, Lease $lease, LeaseAccountSummary $summary): Response
    {
        /** @var User $user */
        $user = $request->user();

        $owns = Tenant::query()->whereKey($lease->tenant_id)->where('user_id', $user->id)->exists();
        abort_unless($owns, 404);

        $lease->load(['tenant.landlord', 'unit.property']);

        return Inertia::render('tenant/lease', [
            'home' => [
                'lease_id' => $lease->id,
                'landlord_name' => $lease->tenant->landlord->display_name,
                'property_name' => $lease->unit->property->name,
                'property_address' => $lease->unit->property->address,
                'unit_label' => $lease->unit->label,
                'starts_on' => $lease->starts_on->toDateString(),
                // The tenant's last day, same as My homes.
                'ends_on' => $lease->lastDay()->toDateString(),
                'cancelled' => $lease->isCancelled(),
                'rent' => $lease->rent,
                'period_label' => $lease->period->label(),
                'status' => $lease->status->value,
                'status_label' => $lease->statusLabel(),
                'late_fee' => $lease->lateFee()->toProps($lease->rent->currency),
            ],
            'account' => $summary->for($lease),
            'invoices' => Invoice::query()
                ->where('lease_id', $lease->id)
                ->with('lines')
                ->orderByDesc('due_on')
                ->orderByDesc('id')
                ->get()
                ->map(fn (Invoice $invoice) => AccountRows::invoice($invoice, canManage: false))
                ->all(),
            'payments' => Payment::query()
                ->where('lease_id', $lease->id)
                ->orderByDesc('paid_on')
                ->orderByDesc('id')
                ->get()
                ->map(fn (Payment $payment) => AccountRows::payment($payment, internal: false, canReverse: false))
                ->all(),
        ]);
    }
}
