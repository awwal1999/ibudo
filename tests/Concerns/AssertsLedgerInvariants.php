<?php

namespace Tests\Concerns;

use App\Modules\Billing\Accounting\LeaseAccounts;
use App\Modules\Tenancy\Models\Lease;
use App\Support\BusinessDate;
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

    /**
     * Receivable balance == sum(unpaid invoice totals - paid) - unallocated credit (late fees and waivers move both
     * the total and the ledger), plus every denormalized amount, total and status agrees with its parts, and the
     * tenant payment events agree with the allocations.
     */
    protected function assertLeaseLedgerMatchesInvoices(Lease $lease): void
    {
        $balance = app(LeaseAccounts::class)->receivableBalance($lease)->amount;
        $outstanding = (int) DB::table('invoices')
            ->where('lease_id', $lease->id)
            ->whereIn('status', ['open', 'partially_paid', 'overdue'])
            ->sum(DB::raw('total - paid_amount'));
        $paid = (int) DB::table('payments')->where('lease_id', $lease->id)->where('status', 'succeeded')->sum('amount');
        $allocated = (int) DB::table('payment_allocations')
            ->join('payments', 'payments.id', '=', 'payment_allocations.payment_id')
            ->where('payments.lease_id', $lease->id)
            ->sum('payment_allocations.amount');
        $credit = $paid - $allocated;

        $this->assertSame($outstanding - $credit, $balance, 'Receivable balance != open invoice balances - unallocated credit.');
        $this->assertGreaterThanOrEqual(0, $credit, 'Payments are over-allocated.');
        $this->assertTrue($credit === 0 || $outstanding === 0, 'Unallocated credit exists while invoices are outstanding.');

        $this->assertSame(0, DB::table('payment_allocations')
            ->join('payments', 'payments.id', '=', 'payment_allocations.payment_id')
            ->where('payments.lease_id', $lease->id)
            ->where('payments.status', '!=', 'succeeded')
            ->count(), 'A reversed payment still has allocations.');

        $this->assertSame(0, DB::table('invoice_lines')
            ->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')
            ->where('invoices.lease_id', $lease->id)
            ->whereRaw('invoice_lines.paid_amount <> (select coalesce(sum(pa.amount), 0) from payment_allocations pa where pa.invoice_line_id = invoice_lines.id)')
            ->count(), 'A line paid_amount differs from its allocations.');

        $this->assertSame(0, DB::table('invoices')
            ->where('lease_id', $lease->id)
            ->whereRaw('paid_amount <> (select coalesce(sum(l.paid_amount), 0) from invoice_lines l where l.invoice_id = invoices.id)')
            ->count(), 'An invoice paid_amount differs from its lines.');

        $this->assertSame(0, DB::table('invoices')
            ->where('lease_id', $lease->id)
            ->whereRaw('total <> (select coalesce(sum(l.amount), 0) from invoice_lines l where l.invoice_id = invoices.id and l.waived_at is null)')
            ->count(), 'An invoice total differs from its unwaived lines.');

        $this->assertSame(0, DB::table('invoice_lines')
            ->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')
            ->where('invoices.lease_id', $lease->id)
            ->where('invoice_lines.type', 'late_fee')
            ->where('invoices.kind', '!=', 'period')
            ->count(), 'A late fee is on a one-off invoice.');

        // Overdue only while money is owed after the due date. A past-due invoice untouched since midnight may still
        // read open or part paid until invoices:mark-overdue runs (accepted lag), never the other way round.
        $this->assertSame(0, DB::table('invoices')
            ->where('lease_id', $lease->id)
            ->where('status', '!=', 'void')
            ->whereRaw(
                "not ((status = 'overdue' and paid_amount < total and due_on < ?) or status = case when paid_amount = total then 'paid' when paid_amount = 0 then 'open' else 'partially_paid' end)",
                [BusinessDate::today()->toDateString()],
            )
            ->count(), 'An invoice status disagrees with its paid amount or due date.');

        // Every allocation share became one payment event; a reversal releases both together.
        $liveShares = (int) DB::table('tenant_payment_events')
            ->where('lease_id', $lease->id)
            ->whereNotNull('payment_id')
            ->whereNull('reversed_at')
            ->sum('amount');
        $this->assertSame($allocated, $liveShares, 'Live payment events differ from live allocations.');

        $this->assertSame(0, DB::table('tenant_payment_events')
            ->join('payments', 'payments.id', '=', 'tenant_payment_events.payment_id')
            ->where('tenant_payment_events.lease_id', $lease->id)
            ->where('payments.status', '!=', 'succeeded')
            ->whereNull('tenant_payment_events.reversed_at')
            ->count(), 'A reversed payment still has live payment events.');

        $this->assertEveryJournalBalances();
    }
}
