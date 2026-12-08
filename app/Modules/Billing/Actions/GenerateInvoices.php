<?php

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Data\InvoiceLineData;
use App\Modules\Billing\Enums\InvoiceKind;
use App\Modules\Billing\Enums\InvoiceLineType;
use App\Modules\Billing\Events\InvoicesIssued;
use App\Modules\Billing\Models\ChargeTemplate;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Schedule\LeaseSchedule;
use App\Modules\Portfolio\Models\Landlord;
use App\Modules\Tenancy\Models\Lease;
use App\Support\BusinessDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class GenerateInvoices
{
    public function __construct(
        private readonly LeaseSchedule $schedule,
        private readonly IssueInvoice $issue,
    ) {}

    /**
     * Issue every not-yet-issued period invoice whose start is within the landlord's lead time. Idempotent:
     * the lease row is locked and already-issued periods (void included) are skipped.
     *
     * @return list<Invoice>
     */
    public function handle(Lease $lease, ?CarbonImmutable $today = null): array
    {
        $today ??= BusinessDate::today();

        return DB::transaction(function () use ($lease, $today): array {
            $lease = Lease::query()->whereKey($lease->id)->lockForUpdate()->firstOrFail();
            $leadDays = (int) Landlord::query()->whereKey($lease->landlord_id)->value('invoice_lead_days');
            $cutoff = $today->addDays($leadDays)->toDateString();

            $issuedStarts = Invoice::query()
                ->where('lease_id', $lease->id)
                ->where('kind', InvoiceKind::Period->value)
                ->toBase()
                ->pluck('period_start')
                ->map(fn (mixed $date) => substr((string) $date, 0, 10))
                ->all();

            // Locked so a concurrent template delete waits instead of breaking the line's foreign key.
            $templates = ChargeTemplate::query()
                ->where('lease_id', $lease->id)
                ->where('active', true)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $issued = [];

            foreach ($this->schedule->periods($lease) as $period) {
                if ($period->start->toDateString() > $cutoff) {
                    break;
                }

                if (in_array($period->start->toDateString(), $issuedStarts, true)) {
                    continue;
                }

                $lines = [new InvoiceLineData(InvoiceLineType::Rent, 'Rent', $lease->rent)];

                foreach ($templates as $template) {
                    $lines[] = new InvoiceLineData(InvoiceLineType::Dues, $template->name, $template->amount, $template->id);
                }

                $issued[] = $this->issue->handle($lease, InvoiceKind::Period, $period, $period->start, $lines, $today);
            }

            if ($issued !== []) {
                InvoicesIssued::dispatch($lease->id);
            }

            return $issued;
        });
    }
}
