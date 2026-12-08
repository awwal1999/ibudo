<?php

namespace App\Modules\Billing\Console;

use App\Modules\Billing\Actions\ProcessOverdueInvoices;
use App\Modules\Billing\Enums\InvoiceStatus;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Tenancy\Models\Lease;
use App\Support\BusinessDate;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Throwable;

class MarkOverdueInvoicesCommand extends Command
{
    protected $signature = 'invoices:mark-overdue';

    protected $description = 'Mark unpaid invoices past their due date overdue and add the late fees that are due';

    public function handle(ProcessOverdueInvoices $process): int
    {
        $today = BusinessDate::today();
        $marked = 0;
        $fees = 0;
        $failed = 0;

        // Any lease with an unpaid invoice past due, ended leases included (arrears keep accruing).
        Lease::query()
            ->whereIn('id', Invoice::query()
                ->select('lease_id')
                ->whereIn('status', InvoiceStatus::unpaidValues())
                ->where('due_on', '<', $today->toDateString()))
            ->chunkById(200, function (Collection $leases) use ($process, $today, &$marked, &$fees, &$failed): void {
                foreach ($leases as $lease) {
                    /** @var Lease $lease */
                    try {
                        $result = $process->handle($lease, $today);
                        $marked += $result['overdue'];
                        $fees += $result['late_fees'];
                    } catch (Throwable $e) {
                        report($e);
                        $failed++;
                        $this->error("Lease {$lease->id}: {$e->getMessage()}");
                    }
                }
            });

        $this->info("Marked {$marked} invoice(s) overdue; added {$fees} late fee(s); {$failed} lease(s) failed.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
