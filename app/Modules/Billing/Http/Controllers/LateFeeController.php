<?php

namespace App\Modules\Billing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Admin\Audit\AuditLogger;
use App\Modules\Billing\Actions\WaiveLateFee;
use App\Modules\Billing\Exceptions\LateFeeNotWaivableException;
use App\Modules\Billing\Models\InvoiceLine;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * Late-fee write-offs. Audited for owners and managers alike (money write).
 */
class LateFeeController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function waive(Request $request, InvoiceLine $invoiceLine, WaiveLateFee $waiveLateFee): RedirectResponse
    {
        Gate::authorize('waiveLateFee', $invoiceLine->invoice);

        /** @var User $user */
        $user = $request->user();

        try {
            $line = $waiveLateFee->handle($invoiceLine, $user);
        } catch (LateFeeNotWaivableException $e) {
            return back()->withErrors(['invoice' => $e->getMessage()]);
        }

        // From the values the action saw under the lock: the waive subtracts exactly the line amount.
        $invoice = $line->invoice;
        $before = ['total' => $invoice->total->amount + $line->amount->amount];

        $this->audit->record('invoice.late_fee_waived', $invoice, $before, [
            'line_id' => $line->id,
            'late_fee_seq' => $line->late_fee_seq,
            'amount' => $line->amount->amount,
            'total' => $invoice->total->amount,
            'currency' => $line->amount->currency,
        ], $invoice->landlord_id);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Late fee waived.']);

        return back();
    }
}
