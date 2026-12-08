<?php

namespace App\Modules\Payments\Actions;

use App\Models\User;
use App\Modules\Billing\Accounting\LeaseAccounts;
use App\Modules\Ledger\Posting\JournalLine;
use App\Modules\Ledger\Posting\PostJournal;
use App\Modules\Payments\Allocation\AllocateLeasePayments;
use App\Modules\Payments\Enums\PaymentMethod;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Tenancy\Models\Lease;
use App\Support\IdempotencyKeyConflict;
use App\Support\LeaseCancelledException;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * The tenant paid the landlord directly: Dr landlord payable / Cr tenant receivable, then allocate.
 */
final class RecordOfflinePayment
{
    public const PROOF_DISK = 'local';

    public function __construct(
        private readonly PostJournal $post,
        private readonly LeaseAccounts $accounts,
        private readonly AllocateLeasePayments $allocate,
    ) {}

    public function handle(
        Lease $lease,
        Money $amount,
        CarbonImmutable $paidOn,
        ?string $note,
        ?UploadedFile $proof,
        User $recordedBy,
        ?string $idempotencyKey = null,
    ): Payment {
        if ($amount->amount <= 0) {
            throw new InvalidArgumentException('A payment must be more than zero.');
        }

        $path = null;

        if ($proof !== null) {
            $stored = $proof->store("payment-proofs/{$lease->landlord_id}", self::PROOF_DISK);

            if ($stored === false) {
                throw new RuntimeException('The proof file could not be stored.');
            }

            $path = $stored;
        }

        try {
            $payment = DB::transaction(function () use ($lease, $amount, $paidOn, $note, $path, $recordedBy, $idempotencyKey): Payment {
                $locked = Lease::query()->whereKey($lease->id)->lockForUpdate()->firstOrFail();

                // The lease lock serializes a double submit, so the second request sees the first one's row.
                // Checked before the cancel guard so a retry after a cancel still replays.
                if ($idempotencyKey !== null) {
                    $existing = $this->findByKey($locked->landlord_id, $idempotencyKey);

                    if ($existing !== null) {
                        if ($existing->lease_id !== $locked->id) {
                            throw new IdempotencyKeyConflict;
                        }

                        return $existing;
                    }
                }

                // Re-checked under the lock: a cancel may have committed after the policy check.
                if ($locked->isCancelled()) {
                    throw new LeaseCancelledException;
                }

                $payment = new Payment;
                $payment->forceFill([
                    'landlord_id' => $locked->landlord_id,
                    'lease_id' => $locked->id,
                    'tenant_id' => $locked->tenant_id,
                    'method' => PaymentMethod::Offline,
                    'amount' => $amount,
                    'status' => PaymentStatus::Succeeded,
                    'paid_on' => $paidOn,
                    'note' => $note,
                    'proof_path' => $path,
                    'recorded_by_user_id' => $recordedBy->id,
                    'idempotency_key' => $idempotencyKey,
                ])->save();

                $this->post->handle("Offline payment #{$payment->id} recorded", $locked->landlord_id, $payment, [
                    JournalLine::debit($this->accounts->payable($locked), $amount),
                    JournalLine::credit($this->accounts->receivable($locked), $amount),
                ]);

                $this->allocate->handle($locked->id);

                return $payment;
            });
        } catch (Throwable $e) {
            if ($path !== null) {
                Storage::disk(self::PROOF_DISK)->delete($path);
            }

            // Same key posted to two leases at once: the lease locks do not serialize them, the unique index does.
            // Only the key index counts: anything else is a different failure and is rethrown.
            if ($e instanceof UniqueConstraintViolationException && $idempotencyKey !== null) {
                $winner = $this->findByKey($lease->landlord_id, $idempotencyKey);

                if ($winner !== null) {
                    if ($winner->lease_id !== $lease->id) {
                        throw new IdempotencyKeyConflict;
                    }

                    return $winner;
                }
            }

            throw $e;
        }

        if (! $payment->wasRecentlyCreated && $path !== null) {
            Storage::disk(self::PROOF_DISK)->delete($path);
        }

        return $payment;
    }

    private function findByKey(int $landlordId, string $key): ?Payment
    {
        return Payment::query()->where('landlord_id', $landlordId)->where('idempotency_key', $key)->first();
    }
}
