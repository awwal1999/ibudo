<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;

trait AssertsLedgerInvariants
{
    /**
     * Every journal has >= 2 entries in one currency and its debits equal its credits.
     */
    protected function assertEveryJournalBalances(): void
    {
        $bad = DB::table('ledger_entries')
            ->select('journal_id')
            ->groupBy('journal_id')
            ->havingRaw("sum(case when direction = 'debit' then amount else -amount end) <> 0 or count(distinct currency) > 1 or count(*) < 2")
            ->pluck('journal_id')
            ->all();

        $this->assertSame([], $bad, 'Unbalanced journals: '.implode(', ', $bad));

        $empty = DB::table('journals')
            ->whereNotExists(fn ($entries) => $entries->selectRaw('1')->from('ledger_entries')->whereColumn('ledger_entries.journal_id', 'journals.id'))
            ->count();

        $this->assertSame(0, $empty, 'A journal has no entries.');
    }
}
