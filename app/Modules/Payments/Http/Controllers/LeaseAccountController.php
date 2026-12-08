<?php

namespace App\Modules\Payments\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Billing\Models\ChargeTemplate;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Payments\Actions\CancelLease;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Presenters\AccountRows;
use App\Modules\Payments\Queries\LeaseAccountSummary;
use App\Modules\Tenancy\Enums\LateFeeType;
use App\Modules\Tenancy\Models\Lease;
use App\Support\BusinessDate;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class LeaseAccountController extends Controller
{
    public function show(Lease $lease, LeaseAccountSummary $summary): Response
    {
        Gate::authorize('view', $lease);

        $lease->loadMissing(['tenant', 'unit.property']);
        $canManageCharges = Gate::allows('create', [ChargeTemplate::class, $lease]);
        $canRecord = Gate::allows('create', [Payment::class, $lease]);
        $canViewPayments = Gate::allows('viewAny', Payment::class);
        $canCancel = Gate::allows('cancel', $lease) && CancelLease::refusal($lease) === null;

        return Inertia::render('leases/show', [
            'lease' => [
                'id' => $lease->id,
                'tenant' => ['id' => $lease->tenant->id, 'name' => $lease->tenant->name],
                'unit_label' => $lease->unit->label,
                'property_name' => $lease->unit->property->name,
                'starts_on' => $lease->starts_on->toDateString(),
                'ends_on' => $lease->ends_on->toDateString(),
                'terminated_on' => $lease->terminated_on?->toDateString(),
                'cancelled' => $lease->isCancelled(),
                'billing_starts_on' => $lease->billing_starts_on->toDateString(),
                'period_label' => $lease->period->label(),
                'rent' => $lease->rent,
                'status' => $lease->status->value,
                'status_label' => $lease->statusLabel(),
                'late_fee' => $lease->lateFee()->toProps($lease->rent->currency),
            ],
            'account' => $canViewPayments ? $summary->for($lease) : null,
            'invoices' => Invoice::query()
                ->where('lease_id', $lease->id)
                ->with('lines')
                ->orderByDesc('due_on')
                ->orderByDesc('id')
                ->get()
                // The void policy reads the lease (and its unit): reuse the loaded one instead of a query per row.
                ->map(fn (Invoice $invoice) => AccountRows::invoice(
                    $invoice->setRelation('lease', $lease),
                    Gate::allows('voidInvoice', $invoice),
                    Gate::allows('waiveLateFee', $invoice),
                ))
                ->all(),
            'payments' => $canViewPayments
                ? Payment::query()
                    ->where('lease_id', $lease->id)
                    ->with('recordedBy')
                    ->orderByDesc('paid_on')
                    ->orderByDesc('id')
                    ->get()
                    ->map(fn (Payment $payment) => AccountRows::payment(
                        $payment->setRelation('lease', $lease),
                        internal: true,
                        canReverse: Gate::allows('reverse', $payment),
                    ))
                    ->all()
                : null,
            'templates' => ChargeTemplate::query()
                ->where('lease_id', $lease->id)
                ->orderBy('id')
                ->get()
                ->map(fn (ChargeTemplate $template) => AccountRows::template($template))
                ->all(),
            'late_fee_types' => LateFeeType::options(),
            'today' => BusinessDate::today()->toDateString(),
            'can' => [
                'manage_charges' => $canManageCharges,
                'record_payment' => $canRecord,
                'view_payments' => $canViewPayments,
                'cancel' => $canCancel,
                'manage_late_fee' => Gate::allows('manageLateFee', $lease),
            ],
        ]);
    }
}
