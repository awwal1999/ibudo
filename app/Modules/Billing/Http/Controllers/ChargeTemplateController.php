<?php

namespace App\Modules\Billing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Admin\Audit\AuditLogger;
use App\Modules\Billing\Http\Requests\ChargeTemplateRequest;
use App\Modules\Billing\Models\ChargeTemplate;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * Recurring dues on a lease. Audited for owners and managers alike (money settings).
 *
 * Amounts always use the lease's rent currency: invoice generation puts dues on the rent invoice,
 * and a journal must be single-currency.
 */
class ChargeTemplateController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function store(ChargeTemplateRequest $request, Lease $lease): RedirectResponse
    {
        Gate::authorize('create', [ChargeTemplate::class, $lease]);

        $template = ChargeTemplate::newFor(
            $lease,
            (string) $request->validated('name'),
            Money::fromDecimal((string) $request->validated('amount'), $lease->rent->currency),
        );

        $this->audit->record('charge_template.created', $template, after: $this->auditable($template), landlordId: $lease->landlord_id);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Dues added. They apply to rent invoices issued from now on.']);

        return back();
    }

    public function update(ChargeTemplateRequest $request, ChargeTemplate $chargeTemplate): RedirectResponse
    {
        Gate::authorize('update', $chargeTemplate);

        DB::transaction(function () use ($request, $chargeTemplate): void {
            // Same lock order as invoice generation (lease, then templates) so the two cannot deadlock.
            $lease = Lease::query()->whereKey($chargeTemplate->lease_id)->lockForUpdate()->firstOrFail();
            $template = ChargeTemplate::query()->whereKey($chargeTemplate->id)->lockForUpdate()->firstOrFail();

            $before = $this->auditable($template);

            $template->fill([
                'name' => (string) $request->validated('name'),
                'amount' => Money::fromDecimal((string) $request->validated('amount'), $lease->rent->currency),
                'active' => $request->boolean('active', $template->active),
            ])->save();

            $this->audit->record('charge_template.updated', $template, $before, $this->auditable($template), $template->landlord_id);
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Dues updated.']);

        return back();
    }

    public function destroy(ChargeTemplate $chargeTemplate): RedirectResponse
    {
        Gate::authorize('delete', $chargeTemplate);

        DB::transaction(function () use ($chargeTemplate): void {
            // Same lock order as invoice generation (lease, then templates) so the two cannot deadlock.
            Lease::query()->whereKey($chargeTemplate->lease_id)->lockForUpdate()->firstOrFail();
            $template = ChargeTemplate::query()->whereKey($chargeTemplate->id)->lockForUpdate()->firstOrFail();

            $before = $this->auditable($template);
            $template->delete();

            $this->audit->record('charge_template.deleted', $template, $before, landlordId: $template->landlord_id);
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Dues removed.']);

        return back();
    }

    /**
     * @return array<string, mixed>
     */
    private function auditable(ChargeTemplate $template): array
    {
        return [
            'lease_id' => $template->lease_id,
            'name' => $template->name,
            'amount' => $template->amount->amount,
            'currency' => $template->amount->currency,
            'active' => $template->active,
        ];
    }
}
