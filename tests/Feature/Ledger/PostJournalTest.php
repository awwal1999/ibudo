<?php

namespace Tests\Feature\Ledger;

use App\Modules\Ledger\Accounts\LedgerAccounts;
use App\Modules\Ledger\Enums\AccountKind;
use App\Modules\Ledger\Enums\EntryDirection;
use App\Modules\Ledger\Exceptions\UnbalancedJournalException;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Models\LedgerEntry;
use App\Modules\Ledger\Posting\JournalLine;
use App\Modules\Ledger\Posting\PostJournal;
use App\Modules\Ledger\Queries\Balances;
use App\Modules\Portfolio\Models\Landlord;
use App\Support\Money;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\Concerns\CreatesLandlords;
use Tests\TestCase;

class PostJournalTest extends TestCase
{
    use CreatesLandlords, RefreshDatabase;

    /**
     * @return array{Landlord, LedgerAccount, LedgerAccount}
     */
    private function accounts(string $currency = 'NGN'): array
    {
        $landlord = $this->createLandlord();
        $accounts = app(LedgerAccounts::class);

        return [
            $landlord,
            $accounts->resolve('lease', 1, AccountKind::TenantReceivable, $currency),
            $accounts->resolve('landlord', $landlord->id, AccountKind::LandlordPayable, $currency),
        ];
    }

    public function test_balanced_journal_is_posted_and_balances_follow(): void
    {
        [$landlord, $receivable, $payable] = $this->accounts();

        $journal = app(PostJournal::class)->handle('Invoice issued', $landlord->id, $landlord, [
            JournalLine::debit($receivable, Money::of(100000, 'NGN')),
            JournalLine::credit($payable, Money::of(100000, 'NGN')),
        ]);

        $this->assertSame($landlord->id, $journal->landlord_id);
        $this->assertSame($landlord->getMorphClass(), $journal->reference_type);
        $this->assertSame($landlord->id, $journal->reference_id);
        $this->assertCount(2, $journal->entries);
        $this->assertSame(EntryDirection::Debit, $journal->entries->firstWhere('ledger_account_id', $receivable->id)?->direction);
        $balances = app(Balances::class);
        $this->assertSame(100000, $balances->of($receivable)->amount);
        $this->assertSame(-100000, $balances->of($payable)->amount);
        $this->assertSame(100000, $balances->ofOwner('lease', 1, AccountKind::TenantReceivable, 'NGN')->amount);
        $this->assertTrue($balances->ofOwner('lease', 999, AccountKind::TenantReceivable, 'NGN')->isZero());
    }

    public function test_unbalanced_mixed_currency_non_positive_and_single_line_journals_are_rejected(): void
    {
        [$landlord, $receivable, $payable] = $this->accounts();
        $usdPayable = app(LedgerAccounts::class)->resolve('landlord', $landlord->id, AccountKind::LandlordPayable, 'USD');
        $post = app(PostJournal::class);

        $cases = [
            [JournalLine::debit($receivable, Money::of(100, 'NGN')), JournalLine::credit($payable, Money::of(99, 'NGN'))],
            [JournalLine::debit($receivable, Money::of(100, 'NGN')), JournalLine::credit($usdPayable, Money::of(100, 'USD'))],
            [JournalLine::debit($receivable, Money::of(100, 'USD')), JournalLine::credit($payable, Money::of(100, 'USD'))],
            [JournalLine::debit($receivable, Money::of(0, 'NGN')), JournalLine::credit($payable, Money::of(0, 'NGN'))],
            [JournalLine::debit($receivable, Money::of(-5, 'NGN')), JournalLine::credit($payable, Money::of(-5, 'NGN'))],
            [JournalLine::debit($receivable, Money::of(100, 'NGN'))],
        ];

        foreach ($cases as $index => $lines) {
            try {
                $post->handle('Bad', $landlord->id, $landlord, $lines);
                $this->fail("Case {$index} was posted");
            } catch (UnbalancedJournalException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(0, Journal::count());
        $this->assertSame(0, LedgerEntry::count());
    }

    public function test_account_resolution_is_idempotent(): void
    {
        $accounts = app(LedgerAccounts::class);

        $first = $accounts->resolve('lease', 7, AccountKind::TenantReceivable, 'NGN');
        $second = $accounts->resolve('lease', 7, AccountKind::TenantReceivable, 'NGN');

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, LedgerAccount::count());
    }

    public function test_models_refuse_updates_and_deletes(): void
    {
        [$landlord, $receivable, $payable] = $this->accounts();
        $journal = app(PostJournal::class)->handle('Issued', $landlord->id, $landlord, [
            JournalLine::debit($receivable, Money::of(500, 'NGN')),
            JournalLine::credit($payable, Money::of(500, 'NGN')),
        ]);
        $entry = $journal->entries->firstOrFail();

        foreach ([
            fn () => $journal->forceFill(['description' => 'Changed'])->save(),
            fn () => $journal->delete(),
            fn () => $entry->forceFill(['amount' => 1])->save(),
            fn () => $entry->delete(),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('A ledger row was changed');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_database_refuses_updates_and_deletes(): void
    {
        [$landlord, $receivable, $payable] = $this->accounts();
        app(PostJournal::class)->handle('Issued', $landlord->id, $landlord, [
            JournalLine::debit($receivable, Money::of(500, 'NGN')),
            JournalLine::credit($payable, Money::of(500, 'NGN')),
        ]);

        foreach ([
            fn () => DB::table('ledger_entries')->update(['amount' => 1]),
            fn () => DB::table('ledger_entries')->delete(),
            fn () => DB::table('journals')->update(['description' => 'x']),
            fn () => DB::table('journals')->delete(),
        ] as $attempt) {
            try {
                // Savepoint so the outer test transaction survives the trigger error.
                DB::transaction($attempt);
                $this->fail('The database allowed a ledger change');
            } catch (QueryException $e) {
                $this->assertStringContainsString('append-only', $e->getMessage());
            }
        }

        $this->assertSame(2, LedgerEntry::count());
    }
}
