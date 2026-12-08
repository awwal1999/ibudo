<?php

namespace App\Modules\Billing\Console;

use App\Modules\Billing\Actions\GenerateInvoices;
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Models\Lease;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Throwable;

class GenerateInvoicesCommand extends Command
{
    protected $signature = 'invoices:generate';

    protected $description = 'Issue rent and dues invoices for lease periods within each landlord\'s lead time';

    public function handle(GenerateInvoices $generate): int
    {
        $issued = 0;
        $failed = 0;

        Lease::query()
            ->whereIn('status', [LeaseStatus::Active->value, LeaseStatus::Upcoming->value])
            ->chunkById(200, function (Collection $leases) use ($generate, &$issued, &$failed): void {
                foreach ($leases as $lease) {
                    /** @var Lease $lease */
                    try {
                        $issued += count($generate->handle($lease));
                    } catch (Throwable $e) {
                        report($e);
                        $failed++;
                        $this->error("Lease {$lease->id}: {$e->getMessage()}");
                    }
                }
            });

        $this->info("Issued {$issued} invoice(s); {$failed} lease(s) failed.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
