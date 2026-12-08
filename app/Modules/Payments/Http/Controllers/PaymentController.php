<?php

namespace App\Modules\Payments\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Admin\Audit\AuditLogger;
use App\Modules\Payments\Actions\RecordOfflinePayment;
use App\Modules\Payments\Actions\ReversePayment;
use App\Modules\Payments\Exceptions\PaymentNotReversibleException;
use App\Modules\Payments\Http\Requests\RecordPaymentRequest;
use App\Modules\Payments\Http\Requests\ReversePaymentRequest;
use App\Modules\Payments\Models\Payment;
use App\Modules\Tenancy\Models\Lease;
use App\Support\IdempotencyKeyConflict;
use App\Support\LeaseCancelledException;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Offline payments. Audited for owners and managers alike (money writes).
 */
class PaymentController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function store(RecordPaymentRequest $request, Lease $lease, RecordOfflinePayment $recordPayment): RedirectResponse
    {
        Gate::authorize('create', [Payment::class, $lease]);

        try {
            $payment = $recordPayment->handle(
                $lease,
                Money::fromDecimal((string) $request->validated('amount'), $lease->rent->currency),
                CarbonImmutable::parse((string) $request->validated('paid_on')),
                $request->note(),
                $request->proof(),
                $this->user($request),
                (string) $request->validated('idempotency_key'),
            );
        } catch (IdempotencyKeyConflict $e) {
            return back()->withErrors(['idempotency_key' => $e->getMessage()]);
        } catch (LeaseCancelledException $e) {
            return back()->withErrors(['lease' => $e->getMessage()]);
        }

        if (! $payment->wasRecentlyCreated) {
            Inertia::flash('toast', ['type' => 'success', 'message' => 'Payment already recorded.']);

            return back();
        }

        $this->audit->record('payment.recorded', $payment, after: [
            'lease_id' => $lease->id,
            'amount' => $payment->amount->amount,
            'currency' => $payment->amount->currency,
            'paid_on' => $payment->paid_on->toDateString(),
            'has_proof' => $payment->proof_path !== null,
        ], landlordId: $lease->landlord_id);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Payment recorded.']);

        return back();
    }

    public function reverse(ReversePaymentRequest $request, Payment $payment, ReversePayment $reversePayment): RedirectResponse
    {
        Gate::authorize('reverse', $payment);

        $reason = (string) $request->validated('reason');

        try {
            $payment = $reversePayment->handle($payment, $reason, $this->user($request));
        } catch (PaymentNotReversibleException $e) {
            return back()->withErrors(['payment' => $e->getMessage()]);
        }

        $this->audit->record('payment.reversed', $payment, ['status' => 'succeeded'], [
            'status' => $payment->status->value,
            'amount' => $payment->amount->amount,
            'reason' => $reason,
        ], $payment->landlord_id);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Payment reversed.']);

        return back();
    }

    public function proof(Payment $payment): StreamedResponse
    {
        Gate::authorize('view', $payment);

        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk(RecordOfflinePayment::PROOF_DISK);
        $path = $payment->proof_path;

        abort_if($path === null || ! $disk->exists($path), 404);

        // Uploaded content: stop browsers from sniffing it into something executable.
        return $disk->download($path, "payment-{$payment->id}-proof.".pathinfo($path, PATHINFO_EXTENSION), [
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
