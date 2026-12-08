<?php

namespace App\Modules\Billing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Admin\Audit\AuditLogger;
use App\Modules\Billing\Actions\CreateOneOffCharge;
use App\Modules\Billing\Actions\VoidInvoice;
use App\Modules\Billing\Exceptions\InvoiceNotVoidableException;
use App\Modules\Billing\Http\Requests\OneOffChargeRequest;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Tenancy\Models\Lease;
use App\Support\BusinessDate;
use App\Support\IdempotencyKeyConflict;
use App\Support\LeaseCancelledException;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

class InvoiceController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function store(OneOffChargeRequest $request, Lease $lease, CreateOneOffCharge $createCharge): RedirectResponse
    {
        Gate::authorize('create', [Invoice::class, $lease]);

        $dueOn = $request->validated('due_on');

        try {
            $invoice = $createCharge->handle(
                $lease,
                (string) $request->validated('name'),
                Money::fromDecimal((string) $request->validated('amount'), $lease->rent->currency),
                is_string($dueOn) ? CarbonImmutable::parse($dueOn) : BusinessDate::today(),
                (string) $request->validated('idempotency_key'),
            );
        } catch (IdempotencyKeyConflict $e) {
            return back()->withErrors(['idempotency_key' => $e->getMessage()]);
        } catch (LeaseCancelledException $e) {
            return back()->withErrors(['lease' => $e->getMessage()]);
        }

        if (! $invoice->wasRecentlyCreated) {
            Inertia::flash('toast', ['type' => 'success', 'message' => 'Charge already added.']);

            return back();
        }

        $this->audit->record('invoice.one_off_created', $invoice, after: [
            'lease_id' => $lease->id,
            'name' => (string) $request->validated('name'),
            'total' => $invoice->total->amount,
            'currency' => $invoice->total->currency,
            'due_on' => $invoice->due_on->toDateString(),
        ], landlordId: $lease->landlord_id);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Charge added.']);

        return back();
    }

    public function markVoid(Request $request, Invoice $invoice, VoidInvoice $voidInvoice): RedirectResponse
    {
        Gate::authorize('voidInvoice', $invoice);

        /** @var User $user */
        $user = $request->user();
        $before = ['status' => $invoice->status->value];

        try {
            $invoice = $voidInvoice->handle($invoice, $user);
        } catch (InvoiceNotVoidableException $e) {
            return back()->withErrors(['invoice' => $e->getMessage()]);
        }

        $this->audit->record('invoice.voided', $invoice, $before, [
            'status' => $invoice->status->value,
            'total' => $invoice->total->amount,
        ], $invoice->landlord_id);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Invoice voided.']);

        return back();
    }
}
