<?php

namespace App\Modules\Payments\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Admin\Audit\AuditLogger;
use App\Modules\Billing\Exceptions\InvoiceNotVoidableException;
use App\Modules\Payments\Actions\CancelLease;
use App\Modules\Payments\Exceptions\LeaseNotCancellableException;
use App\Modules\Tenancy\Models\Lease;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

class LeaseCancellationController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function __invoke(Request $request, Lease $lease, CancelLease $cancelLease): RedirectResponse
    {
        Gate::authorize('cancel', $lease);

        /** @var User $user */
        $user = $request->user();
        $before = ['status' => $lease->status->value, 'terminated_on' => $lease->terminated_on?->toDateString()];

        try {
            $voided = $cancelLease->handle($lease, $user);
        } catch (LeaseNotCancellableException|InvoiceNotVoidableException $e) {
            return back()->withErrors(['lease' => $e->getMessage()]);
        }

        $this->audit->record('lease.cancelled', $lease, $before, [
            'status' => $lease->status->value,
            'terminated_on' => $lease->terminated_on?->toDateString(),
            'voided_invoice_ids' => $voided,
        ], $lease->landlord_id);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Lease cancelled. Its unpaid invoices were voided.']);

        return to_route('tenants.show', $lease->tenant_id);
    }
}
