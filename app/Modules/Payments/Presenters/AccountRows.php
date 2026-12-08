<?php

namespace App\Modules\Payments\Presenters;

use App\Modules\Billing\Enums\InvoiceLineType;
use App\Modules\Billing\Enums\InvoiceStatus;
use App\Modules\Billing\Models\ChargeTemplate;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\InvoiceLine;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Support\Money;

/**
 * Array shapes for invoices, payments and dues shared by the landlord and tenant pages.
 */
final class AccountRows
{
    /**
     * @param  bool  $canManage  void permission for this invoice (row policy)
     * @param  bool  $canWaive  late-fee waive permission for this invoice (row policy)
     * @return array<string, mixed>
     */
    public static function invoice(Invoice $invoice, bool $canManage, bool $canWaive = false): array
    {
        $void = $invoice->status === InvoiceStatus::Void;

        return [
            'id' => $invoice->id,
            'kind' => $invoice->kind->value,
            'period_start' => $invoice->period_start?->toDateString(),
            'period_end' => $invoice->period_end?->toDateString(),
            'due_on' => $invoice->due_on->toDateString(),
            'status' => $invoice->status->value,
            'status_label' => $invoice->status->label(),
            'total' => $invoice->total,
            'paid_amount' => $invoice->paid_amount,
            'outstanding' => $void ? Money::zero($invoice->total->currency) : $invoice->outstanding(),
            'lines' => $invoice->lines->map(fn (InvoiceLine $line) => [
                'id' => $line->id,
                'type' => $line->type->value,
                'type_label' => $line->type->label(),
                'name' => $line->name,
                'amount' => $line->amount,
                'paid_amount' => $line->paid_amount,
                'waived' => $line->isWaived(),
                'can_waive' => $canWaive
                    && ! $void
                    && $line->type === InvoiceLineType::LateFee
                    && ! $line->isWaived()
                    && $line->paid_amount->isZero(),
            ])->values()->all(),
            'can_void' => $canManage && ! $void && $invoice->paid_amount->isZero(),
        ];
    }

    /**
     * @param  bool  $internal  Landlord-side view: includes the note, proof flag, recorder and reversal reason.
     * @return array<string, mixed>
     */
    public static function payment(Payment $payment, bool $internal, bool $canReverse): array
    {
        return [
            'id' => $payment->id,
            'paid_on' => $payment->paid_on->toDateString(),
            'amount' => $payment->amount,
            'method_label' => $payment->method->label(),
            'status' => $payment->status->value,
            'status_label' => $payment->status->label(),
            'note' => $internal ? $payment->note : null,
            'has_proof' => $internal && $payment->proof_path !== null,
            'recorded_by' => $internal ? $payment->recordedBy?->name : null,
            'reversal_reason' => $internal ? $payment->reversal_reason : null,
            'can_reverse' => $canReverse && $payment->status === PaymentStatus::Succeeded,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function template(ChargeTemplate $template): array
    {
        return [
            'id' => $template->id,
            'name' => $template->name,
            'amount' => $template->amount,
            'amount_input' => $template->amount->toDecimalString(),
            'active' => $template->active,
        ];
    }
}
