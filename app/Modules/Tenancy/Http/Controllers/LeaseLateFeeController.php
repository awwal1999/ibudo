<?php

namespace App\Modules\Tenancy\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Admin\Audit\AuditLogger;
use App\Modules\Tenancy\Actions\UpdateLateFee;
use App\Modules\Tenancy\Data\LateFeeSettings;
use App\Modules\Tenancy\Http\Requests\LateFeeRequest;
use App\Modules\Tenancy\Models\Lease;
use App\Support\LeaseCancelledException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * Late-fee settings of a lease. Audited for owners and managers alike (money setting, like dues).
 */
class LeaseLateFeeController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function update(LateFeeRequest $request, Lease $lease, UpdateLateFee $updateLateFee): RedirectResponse
    {
        Gate::authorize('manageLateFee', $lease);

        try {
            [$before, $after] = $updateLateFee->handle($lease, LateFeeSettings::fromInput($request->validated(), $lease->rent->currency));
        } catch (LeaseCancelledException $e) {
            return back()->withErrors(['lease' => $e->getMessage()]);
        }

        if ($before->equals($after)) {
            Inertia::flash('toast', ['type' => 'info', 'message' => 'Nothing changed.']);

            return back();
        }

        $this->audit->record('lease.late_fee_changed', $lease, $before->toAudit(), $after->toAudit(), $lease->landlord_id);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Late fee saved. Fees already on invoices do not change.']);

        return back();
    }
}
