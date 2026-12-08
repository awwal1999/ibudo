<?php

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Data\InvoiceLineData;
use App\Modules\Billing\Enums\InvoiceKind;
use App\Modules\Billing\Enums\InvoiceLineType;
use App\Modules\Billing\Events\InvoicesIssued;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Tenancy\Models\Lease;
use App\Support\IdempotencyKeyConflict;
use App\Support\LeaseCancelledException;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

final class CreateOneOffCharge
{
    public function __construct(private readonly IssueInvoice $issue) {}

    public function handle(Lease $lease, string $name, Money $amount, CarbonImmutable $dueOn, ?string $idempotencyKey = null): Invoice
    {
        try {
            return $this->issueOnce($lease, $name, $amount, $dueOn, $idempotencyKey);
        } catch (UniqueConstraintViolationException $e) {
            // Same key posted to two leases at once: the lease locks do not serialize them, the unique index does.
            // Only the key index counts: any other unique violation is rethrown.
            if ($idempotencyKey !== null) {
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
    }

    private function issueOnce(Lease $lease, string $name, Money $amount, CarbonImmutable $dueOn, ?string $idempotencyKey): Invoice
    {
        return DB::transaction(function () use ($lease, $name, $amount, $dueOn, $idempotencyKey): Invoice {
            $lease = Lease::query()->whereKey($lease->id)->lockForUpdate()->firstOrFail();

            // The lease lock serializes a double submit, so the second request sees the first one's row.
            // Checked before the cancel guard so a retry after a cancel still replays.
            if ($idempotencyKey !== null) {
                $existing = $this->findByKey($lease->landlord_id, $idempotencyKey);

                if ($existing !== null) {
                    if ($existing->lease_id !== $lease->id) {
                        throw new IdempotencyKeyConflict;
                    }

                    return $existing;
                }
            }

            // Re-checked under the lock: a cancel may have committed after the policy check.
            if ($lease->isCancelled()) {
                throw new LeaseCancelledException;
            }

            $invoice = $this->issue->handle($lease, InvoiceKind::OneOff, null, $dueOn, [
                new InvoiceLineData(InvoiceLineType::OneOff, $name, $amount),
            ]);
            $invoice->forceFill(['idempotency_key' => $idempotencyKey])->save();

            InvoicesIssued::dispatch($lease->id);

            return $invoice;
        });
    }

    private function findByKey(int $landlordId, string $key): ?Invoice
    {
        return Invoice::query()->where('landlord_id', $landlordId)->where('idempotency_key', $key)->first();
    }
}
