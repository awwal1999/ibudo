<?php

namespace App\Modules\Ledger\Posting;

use App\Modules\Ledger\Enums\EntryDirection;
use App\Modules\Ledger\Exceptions\UnbalancedJournalException;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Models\LedgerEntry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

final class PostJournal
{
    /**
     * Post a balanced, single-currency journal atomically. Nothing is written when validation fails.
     *
     * @param  list<JournalLine>  $lines
     *
     * @throws UnbalancedJournalException
     */
    public function handle(string $description, ?int $landlordId, Model $reference, array $lines): Journal
    {
        $this->assertBalanced($lines);

        return DB::transaction(function () use ($description, $landlordId, $reference, $lines): Journal {
            $postedAt = now();

            $journal = new Journal;
            $journal->forceFill([
                'landlord_id' => $landlordId,
                'description' => $description,
                'reference_type' => $reference->getMorphClass(),
                'reference_id' => $reference->getKey(),
                'posted_at' => $postedAt,
            ])->save();

            foreach ($lines as $line) {
                $entry = new LedgerEntry;
                $entry->forceFill([
                    'journal_id' => $journal->id,
                    'ledger_account_id' => $line->account->id,
                    'direction' => $line->direction,
                    'amount' => $line->amount->amount,
                    'currency' => $line->amount->currency,
                    'posted_at' => $postedAt,
                ])->save();
            }

            return $journal->load('entries');
        });
    }

    /**
     * @param  list<JournalLine>  $lines
     */
    private function assertBalanced(array $lines): void
    {
        if (count($lines) < 2) {
            throw new UnbalancedJournalException('A journal needs at least two lines.');
        }

        $currency = $lines[0]->amount->currency;
        $debits = 0;
        $credits = 0;

        foreach ($lines as $line) {
            if ($line->amount->currency !== $currency || $line->account->currency !== $currency) {
                throw new UnbalancedJournalException('A journal must use one currency for every line and account.');
            }

            if ($line->amount->amount <= 0) {
                throw new UnbalancedJournalException('Journal amounts must be positive.');
            }

            if ($line->direction === EntryDirection::Debit) {
                $debits += $line->amount->amount;
            } else {
                $credits += $line->amount->amount;
            }
        }

        if ($debits !== $credits) {
            throw new UnbalancedJournalException("Debits ({$debits}) do not equal credits ({$credits}).");
        }
    }
}
