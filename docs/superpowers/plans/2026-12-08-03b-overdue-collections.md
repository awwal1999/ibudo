# Phase 3b: Overdue and Collections Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Unpaid invoices past their due date read `overdue` everywhere and stay correct on every write; a daily job marks them and adds per-lease late fees (off by default) that landlords can waive; every payment outcome is kept as a tenant payment event shown on the tenant page; the landlord dashboard shows expected vs collected (month, year) and the overdue list.

**Architecture:** No new modules. `Tenancy` owns the lease late-fee settings (columns, `LateFeeType`, `LateFeeSettings`, the edit endpoint) and a `TenantPaymentHistory` contract it renders on the tenant page. `Billing` (may import `Tenancy`, `Ledger`) owns the one status rule (`InvoiceStatus::for`), late-fee lines, the daily `invoices:mark-overdue` job (`ProcessOverdueInvoices`), waiving, and dispatches `Billing\Events\OverdueInvoicesFound`. `Payments` (may import `Billing`, `Ledger`, `Tenancy`) owns `tenant_payment_events` (written from allocation, reversal and an `OverdueInvoicesFound` listener), binds the `TenantPaymentHistory` contract, and owns `CollectionsOverview` for the dashboard.

**Tech Stack:** Laravel 13, PHP 8.4, Postgres 17, Inertia 3 + React 19 + TypeScript, Wayfinder, shadcn/ui, PHPUnit 12, Larastan level 7, Pint, vite-plus (oxlint/oxfmt).

Spec: `docs/superpowers/specs/2026-12-07-mvp-core-collections-design.md` (4 cross-cutting, 5.7, 5.8, 8 Dashboard, 10). Roadmap row 3b in `docs/superpowers/plans/2026-12-07-00-roadmap.md`. Previous plan: `docs/superpowers/plans/2026-12-08-03a-ledger-billing.md` ("Deferred to 3b"). Deferred list: `docs/superpowers/plans/phase-2a-deferred.md` (late-fee columns on leases).

## Decisions pending Margaret

Implemented now as described; each is isolated so a different answer changes one class. Do not merge to production before sign-off.

1. **Overdue rule.** An invoice (period or one-off, not void) is `overdue` when today (Lagos) is after `due_on` and `paid_amount < total`. Partly paid and past due is `overdue` (progress stays visible through `paid_amount`). One status function, `InvoiceStatus::for(paid, total, due_on, today)`, is used at issue (`IssueInvoice`), on every `paid_amount` change (`Invoice::syncPaid()` from allocation and reversal), on every total change (late fee, waive) and by the daily job, so paying an overdue invoice makes it `paid` and a reversal on a past-due invoice makes it `overdue` again. Overdue counts as open everywhere money is expected (`InvoiceStatus::unpaidValues()`): allocation, outstanding sums, void (still only when `paid_amount = 0`). Isolated in `InvoiceStatus::for()` and `InvoiceStatus::unpaidValues()`.
2. **Late-fee settings live on the lease.** `late_fee_type` (`none`/`flat`/`percent`, default `none`), `late_fee_value` (kobo for flat, basis points for percent, null for none), `late_fee_grace_days` (0..60, default 0), `late_fee_recurring` (default false). Off by default, no platform default amount (Margaret owes defaults; until then the landlord types them). Set on lease creation (optional section, needs `charges.manage` on top of the lease-create permissions) and changed later on the lease account page by the owner or a manager with `leases.manage` + `charges.manage` (+ `tenants.view`, in scope). Changes are forward only (issued fees never change) and audited as `lease.late_fee_changed` with before/after. Percent is typed as a percentage with up to 2 decimals (5.25) and stored as basis points (525), max 100%. Flat goes through `MoneyAmount`. Isolated in `LateFeeSettings`, `LateFeeRules`, `LeasePolicy::manageLateFee`.
3. **When a late fee applies.** Period invoices only (never one-off charges). First fee when today > `due_on + grace_days` and the invoice is still unpaid. Flat = the value; percent = round-half-up(bps x unpaid non-late-fee amount / 10000) at that moment, minimum 1 kobo. No fee of either type while nothing but late fees is unpaid (no fees on fees). Added as a `late_fee` line on the same invoice (total grows; Dr receivable / Cr payable journal referencing the invoice), audited as `invoice.late_fee_applied` with no actor (system). Isolated in `LateFeeRule`.
4. **Recurring late fees.** With `late_fee_recurring`, fee n (n >= 1) applies when today > (`due_on + grace_days`) shifted by (n - 1) lease periods via `addMonthsNoOverflow` from that anchor (no drift). One fee per step, idempotent through `invoice_lines.late_fee_seq` and the partial unique index `(invoice_id, late_fee_seq) WHERE type = 'late_fee'`. A missed day (job down) catches up every due step at once. Settings are read when the fee is applied. Isolated in `LateFeeRule::stepsDue()`.
5. **Late fees stop** when the invoice is paid or void, or the lease is cancelled. An ended (not cancelled) lease keeps accruing on its unpaid invoices (arrears). Isolated in `ProcessOverdueInvoices`.
6. **Waiving a late fee is a write-off rule.** The owner, or a manager with `charges.manage` (+ `tenants.view`, in scope), may waive one unpaid late-fee line: mirror journal (Dr payable / Cr receivable), `waived_at`/`waived_by_user_id` on the line, invoice total reduced, status recomputed, audited as `invoice.late_fee_waived`. Refused when the line itself has money applied ("Payments are applied to this late fee. Reverse a payment first."); this is stricter than "invoice paid_amount <= new total" and implies it, because allocation pays rent and dues before late fees and a paid fee line cannot lose its allocations without a reversal. A waived step is never applied again (its `late_fee_seq` row stays). Isolated in `WaiveLateFee` and `InvoicePolicy::waiveLateFee`.
7. **Tenant payment events.** `tenant_payment_events` rows are written by Payments: `overdue` once per invoice (non-reversed) when the daily job or a reversal finds it overdue (amount = still owed, `days_late` = today - due_on); `partial` for every share of a payment that leaves the invoice unpaid; `on_time`/`late` for the share that completes the invoice (`days_late = max(0, paid_on - due_on)`; on time when `paid_on <= due_on`). Reversing a payment sets `reversed_at` on its events, and an `on_time` completion sets `reversed_at` on the invoice's live `overdue` event (it was paid on time, only recorded late); rows are never deleted or otherwise changed (Postgres trigger + model guard). The tenant page shows on-time count, late count, average days late and the last 12 events. Placement: the table and every writer live in `Payments` because allocation and reversal live there and the row references `payments`; Billing's daily job never imports Payments, it dispatches `Billing\Events\OverdueInvoicesFound` and the Payments listener `RecordOverdueEvents` writes the rows (same pattern as `InvoicesIssued`). Isolated in `Payments\History\PaymentHistory`.
8. **Dashboard numbers.** For the current landlord, shown to the owner and to managers with `payments.view` (+ `tenants.view`, the payments list rule), scoped to their properties: expected this month = totals of non-void invoices with `due_on` in the current Lagos month; collected this month = succeeded payments with `paid_on` in the month (reversed payments excluded); the same for the current year; overdue total and count of leases, and the 10 leases with the oldest overdue invoice (tenant, unit, property, still owed, days late, link to the lease account page). Vacant units already come from `LandlordOverview`. One currency (the landlord's, NGN). Managers without `payments.view` see the existing dashboard only. Isolated in `Payments\Queries\CollectionsOverview`.
9. **Late fee when an on-time payment is recorded late (final review I1).** Grace days default to 0 and landlords often record bank transfers days after they arrive. Example: flat 5,000 fee, grace 0, invoice due 01-01. The 01-02 run adds the fee. On 01-05 the landlord records the full rent with `paid_on` 01-01. The invoice stays `overdue` with the fee unpaid, the payment is recorded as `partial` (not `on_time`), and the tenant's history shows no on-time payment. If the payment also covered the fee, the fee would be paid and could no longer be waived. Options: (a) when allocation records money with `paid_on <= due_on + grace` that covers every non-fee line, waive that invoice's unpaid late fees automatically (system waiver, null actor, audited); (b) count a fee step as due only if the non-fee lines were unpaid on the step's anchor date, judged by succeeded payments' `paid_on` rather than recording time; (c) keep current behaviour, add an on-page hint next to Waive, and default grace days to a few days. Whichever is chosen needs a test that pins it. Until decided, landlords can waive the fee by hand while it is unpaid.

## Global Constraints

- Module boundaries (enforced by `tests/Feature/ModuleBoundaryTest.php`): `Ledger` imports no other module (`Identity`, `Portfolio`, `Tenancy`, `Billing`, `Payments`, `Admin`); `Billing` must not import `Payments`; `Identity`, `Portfolio`, `Tenancy` import none of `Ledger`, `Billing`, `Payments`. `Billing` and `Payments` may use `Portfolio\Access\*`, `Portfolio\Enums\LandlordPermission`, Portfolio models, `Admin\Audit\AuditLogger` and `App\Models\User` (upstream infrastructure, same as `Tenancy`). Never mention a forbidden namespace even in comments (the test is a string search). Tenancy reaches payment data only through its own contract `Tenancy\Contracts\TenantPaymentHistory`, bound by Payments.
- Money: integer kobo + ISO currency via `App\Support\Money`; never floats. Every user-typed amount goes through `App\Support\Rules\MoneyAmount` (validation) and `Money::fromDecimal()` (parsing); both cap input at ₦999,999,999,999.99 (`Money::MAX_INPUT_AMOUNT = 99_999_999_999_999`). Amounts must be > 0. Percentages are typed as strings and parsed to integer basis points (`LateFeeSettings::percentToBps`), never through floats.
- Money columns are `bigInteger` with Postgres `CHECK` constraints (`> 0`, `paid_amount` within `0..total`); denormalized `paid_amount` always equals the sum of its parts, and `invoices.total` always equals the sum of its unwaived lines.
- Ledger is append-only: `journals` and `ledger_entries` reject `UPDATE`/`DELETE` via a Postgres trigger (`ledger_reject_change()`) AND model `updating`/`deleting` events throwing `LogicException`. Corrections are reversing journals. Every journal has >= 2 lines, one currency, positive amounts and debits == credits, else `UnbalancedJournalException` and nothing is written. Late fee: Dr receivable / Cr payable for the fee. Waive: the mirror. `tenant_payment_events` is append-only too, except setting `reversed_at` once.
- Ledger accounts: `tenant_receivable` per lease (`owner_type = 'lease'`), `landlord_payable` per landlord (`owner_type = 'landlord'`), via `Billing\Accounting\LeaseAccounts`.
- Dates: "today" is `BusinessDate::today()` (`Africa/Lagos`). Date-cast attributes are UTC midnight while `BusinessDate::today()` is Lagos midnight, so compare dates with `->toDateString()` strings, never Carbon instant comparisons across the two. Day counts (`days_late`) are computed between two `CarbonImmutable::parse('Y-m-d')` values, never between a cast date and `BusinessDate::today()`.
- Status: only `InvoiceStatus::for()` decides `open`/`partially_paid`/`paid`/`overdue`; `void` is set only by `VoidInvoice`. Every query that means "money still expected" uses `InvoiceStatus::unpaidValues()` (`open`, `partially_paid`, `overdue`).
- Idempotency and locking: lock order is lease row, then invoices, then invoice lines (`lockForUpdate`). `GenerateInvoices`, `AllocateLeasePayments`, `ProcessOverdueInvoices`, `WaiveLateFee`, `UpdateLateFee`, `RecordOfflinePayment`, `ReversePayment` and `VoidInvoice` all take the lease lock first and are safe to repeat. One late fee per `(invoice_id, late_fee_seq)` (partial unique index). One non-reversed `overdue` event per invoice (partial unique index). User-submitted money writes keep the 3a `idempotency_key` rules (waive and late-fee settings are naturally idempotent: a second waive is refused, an unchanged settings save is "Nothing changed.").
- Allocation (spec 5.7): unallocated money of `succeeded` payments, oldest `paid_on` then id first, applied to invoices in `InvoiceStatus::unpaidValues()` by `due_on` then id, within an invoice lines ordered rent, dues, late_fee, one_off, then line id; waived lines are skipped.
- Void: allowed for the owner or a manager with `charges.manage` (plus `tenants.view` and property scope), only when `paid_amount = 0` (overdue invoices included). Reverse: only `succeeded` payments, reason required; allocations deleted, payment events marked reversed, then allocation re-run.
- Permissions: no new permission keys. Late-fee settings need `tenants.view` + `leases.manage` + `charges.manage` (same as cancel); waive needs `tenants.view` + `charges.manage` (same as void); payment history and dashboard money need `tenants.view` + `payments.view`. Policies check permissions AND property scope; owners pass every check.
- Authorization before validation: FormRequests `authorize()` via the policy, and controllers call `Gate::authorize`. Out-of-scope or foreign records return 403 (policy); tenant-side foreign leases return 404.
- Audit: every Billing/Payments money write is recorded with `AuditLogger::record($action, $subject, $before, $after, $landlordId)` for owners and managers alike. New actions: `lease.late_fee_changed` (Tenancy, `AuditLogger`, money setting, owners too; also written at lease creation when a late fee is set), `invoice.late_fee_applied` (system, actor null, written inside the job transaction), `invoice.late_fee_waived`. Lease creation stays on `ManagerAudit` (`lease.created`, now with a `late_fee` key in `after`).
- Per-row actions on the lease account page come from row policies: each invoice's `can_void` is `Gate::allows('voidInvoice', $invoice)`, each late-fee line's `can_waive` is `Gate::allows('waiveLateFee', $invoice)` plus unpaid, not waived, invoice not void; tenant pages always pass `false`.
- Stale-tab guard (main, PR #5): `resources/js/hooks/use-landlord-header.ts` adds `X-Landlord-Id` to every non-GET Inertia visit and `ResolveCurrentLandlord::HEADER` redirects to the dashboard with an error toast on mismatch. The two new write routes (`leases.late-fee.update`, `invoice-lines.waive`) are landlord-context routes submitted through Inertia `<Form>`, so they are covered with no per-form work.
- Landlord routes use `PortfolioServiceProvider::LANDLORD_MIDDLEWARE`; tenant routes use `TenancyServiceProvider::TENANT_MIDDLEWARE` and are scoped strictly by `tenants.user_id`.
- Scheduler (`routes/console.php`, all `Africa/Lagos`, all `withoutOverlapping()`): `leases:sync-statuses` 00:05, `invoices:generate` 00:10, `invoices:mark-overdue` 00:15 (after generation so tonight's invoices are checked; a lease ended at 00:05 still accrues arrears).
- New migrations: `2026_12_09_000001` .. `2026_12_09_000003`; never edit already-run migrations. Never run `migrate:fresh` without `--env=testing`. Local DB: `php artisan migrate`.
- Frontend: Wayfinder named-route imports from `@/routes/...` (`leases.late-fee.update` -> `@/routes/leases/late-fee` `update`; `invoice-lines.waive` -> `@/routes/invoice-lines` `waive`), kit components, native `<select>`/`<input type="number">`/`<input type="checkbox">`, `ConfirmAction` for waive, `Inertia::flash('toast', ...)` for feedback, `can.*` props per page. No new npm or composer dependencies.
- Copy: plain English, no em dashes, naira shown via `formatMoney`.
- Commands: tests `php artisan test --env=testing <path>`; Larastan `vendor/bin/phpstan analyse --memory-limit=1G`; Pint `vendor/bin/pint --dirty`; Wayfinder `php artisan wayfinder:generate --with-form`; frontend `npx tsc --noEmit` and `npx vp check <files>` (re-run with `--fix` if it only reports formatting).

## Known accepted risks

- **Status lag until 00:15:** writes always recompute the status, but an invoice nobody touched since midnight keeps reading `open`/`partially_paid` until `invoices:mark-overdue` runs. The dashboard computes overdue from `due_on` (no lag); the invariant suite tolerates the lag.
- **Turning late fees on for an old debt catches up:** settings are read at application time, so enabling a recurring fee on a lease whose invoice is 5 periods overdue adds 5 fees on the next run. The settings dialog says so; the landlord can waive. Pending Margaret (decision 4).
- **Events record what happened at allocation time (except on-time completions, which clear the overdue flag):** reversing payment A does not rewrite payment B's `late`/`on_time` event on the same invoice, so an invoice re-completed after a reversal can carry two completing events. Counts are history, not balances.
- **Overdue events of later-voided invoices stay** (the invoice was overdue then). Billing's void path cannot touch Payments' table.
- **Waiving the last unpaid amount settles the invoice without a payment event** (no payment completed it).
- **Percent fees and int64:** bps (<= 10,000) x unpaid amount stays below int64 because typed amounts are capped at `Money::MAX_INPUT_AMOUNT` (3a); an invoice with more than ~9 maximum-size lines could overflow. Not reachable through the UI.
- **Late-fee audit inside the job transaction, other audits after the write** (3a pattern, Phase 8 item).
- **No backfill of 3a data:** 3a is not in production, so existing allocations get no payment events and invoices already past due get their overdue event (with a large `days_late`) on the first 00:15 run. Statuses correct themselves on that run.
- **Double-clicked waive (review M8, not changed):** the second request is correctly refused with "This late fee is already waived." after the success toast; the Inertia form is disabled while processing, so this needs a deliberate double submit. No idempotency key added.
- **Late fee after an on-time payment recorded late (final review I1, decision 9, pending Margaret):** the fee is charged and the payment shows as `partial`; the landlord can waive an unpaid fee by hand. Not changed in code because it is a fee/write-off rule.
- **Cancelled leases (final review I2):** their overdue events stay in the append-only table but `TenantPaymentHistoryQuery` excludes cancelled leases (`Lease::scopeNotCancelled`), so history never shows debts of a lease entered by mistake.
- **Scheduler ordering (final review M1, not changed):** mark-overdue at 00:15 assumes generation (00:10) finishes within 5 minutes; if not, that night's new invoices keep the right status but their overdue event and fees slip one day.
- **Late-fee permission as a validation rule (final review M5, not changed):** a manager without `charges.manage` gets a 422 field error instead of a 403 on the lease form; the section is hidden for them.
- **Re-payment after reversal event pin (review M2 part 2, not added):** the accepted-risk wording was ambiguous about which events stay live, so a test would pin a guess; add it when the behaviour is decided.
- **Per-task Minors not touched (final review triage):** extra tests (quarterly recurrence, void branch of waive, reversal catch-up, NoPaymentHistory), query tuning, input-state-on-type-change, duplicated month and year code. None blocks merge; revisit in Phase 4.
- **Currency is NGN everywhere** (dashboard filters on the landlord currency; mixed currencies out of scope).

## Deferred

- Reminders and late-fee notices (Phase 6), receipts (Phase 4), online payments (Phase 4).
- Margaret: late-fee defaults (platform suggestion per lease period), confirmation of decisions 1 to 9.
- Late fees on one-off charges, capped total late fees per invoice, proration of late fees.
- Dashboard: multi-currency, `reports.view` reports, trend charts, collection rate per property.
- Rewriting payment events after reversals of other payments (see risks).

---

## File Structure

```
app/Modules/Tenancy/
  Enums/LateFeeType.php                      none | flat | percent
  Data/LateFeeSettings.php                   settings value object, percent <-> bps, props, audit shape
  Rules/LateFeePercent.php                   validation rule for a typed percentage
  Http/Requests/LateFeeRules.php             shared late-fee validation rules (create + edit)
  Http/Requests/LateFeeRequest.php           edit request
  Http/Requests/LeaseRequest.php             (modify) late-fee section + charges.manage check
  Actions/UpdateLateFee.php                  forward-only settings change under the lease lock
  Actions/CreateLease.php                    (modify) optional LateFeeSettings
  Models/Lease.php                           (modify) late-fee casts, defaults, lateFee()
  Policies/LeasePolicy.php                   (modify) manageLateFee()
  Http/Controllers/LeaseLateFeeController.php
  Http/Controllers/LeaseController.php       (modify) create props, store passes settings
  Http/Controllers/TenantController.php      (modify) payment_history prop
  Contracts/TenantPaymentHistory.php         contract bound by Payments
  Queries/NoPaymentHistory.php               null default
  TenancyServiceProvider.php, routes.php     (modify)
app/Modules/Billing/
  Enums/InvoiceStatus.php                    (modify) Overdue, for(), unpaidValues()
  Models/Invoice.php                         (modify) refreshStatus(), syncPaid(today), scopeVisibleTo()
  Models/InvoiceLine.php                     (modify) late_fee_seq, waived_at, waived_by_user_id
  Actions/IssueInvoice.php                   (modify) status from InvoiceStatus::for()
  LateFees/LateFeeRule.php                   which steps are due, fee amount
  Actions/{AddLateFee,ProcessOverdueInvoices,WaiveLateFee}.php
  Events/OverdueInvoicesFound.php
  Console/MarkOverdueInvoicesCommand.php
  Exceptions/LateFeeNotWaivableException.php
  Policies/InvoicePolicy.php                 (modify) waiveLateFee()
  Http/Controllers/LateFeeController.php
  BillingServiceProvider.php, routes.php     (modify)
app/Modules/Payments/
  Enums/PaymentEventKind.php
  Models/TenantPaymentEvent.php
  History/PaymentHistory.php                 the only writer of tenant_payment_events
  Listeners/RecordOverdueEvents.php
  Allocation/AllocateLeasePayments.php       (modify) unpaid statuses, skip waived, events
  Actions/ReversePayment.php                 (modify) reverse events, overdue event
  Queries/{LeaseAccountSummary}.php          (modify) unpaid statuses
  Queries/{TenantPaymentHistoryQuery,CollectionsOverview}.php
  Presenters/AccountRows.php                 (modify) waived lines, can_waive
  Http/Controllers/{LeaseAccountController,TenantLeaseController}.php   (modify)
  PaymentsServiceProvider.php                (modify) listener, contract binding
app/Http/Controllers/DashboardController.php (modify) collections prop
routes/console.php                           (modify) invoices:mark-overdue 00:15
database/migrations/2026_12_09_000001_add_late_fee_settings_to_leases_table.php
database/migrations/2026_12_09_000002_add_late_fee_columns_to_invoice_lines_table.php
database/migrations/2026_12_09_000003_create_tenant_payment_events_table.php
resources/js/types/billing.ts, resources/js/lib/billing.ts             (modify)
resources/js/components/late-fee-fields.tsx
resources/js/components/billing/{late-fee-settings,payment-history}.tsx
resources/js/components/billing/invoice-list.tsx                       (modify) waived lines, line actions
resources/js/pages/leases/{create,show}.tsx, resources/js/pages/tenant/lease.tsx   (modify)
resources/js/pages/tenants/show.tsx, resources/js/pages/landlord/dashboard.tsx      (modify)
tests/Unit/Billing/InvoiceStatusTest.php
tests/Unit/Tenancy/LateFeeSettingsTest.php
tests/Concerns/AssertsLedgerInvariants.php   (modify)
tests/Feature/Billing/{OverdueStatusTest,OverdueJobTest,LateFeeTest,WaiveLateFeeTest}.php
tests/Feature/Tenancy/LateFeeSettingsTest.php
tests/Feature/Payments/{PaymentEventsTest,TenantPaymentHistoryTest,CollectionsDashboardTest}.php
tests/Feature/Payments/{LeaseAccountPageTest,TenantLeasePageTest,LedgerInvariantTest,AllocationTest}.php   (modify)
tests/Feature/Billing/{GenerateInvoicesTest,InvoiceHttpTest,OneOffAndVoidTest}.php   (modify) overdue assertions
tests/Feature/RouteInventoryTest.php         (modify)
```

## Task overview and model tier

| # | Task | Suggested model |
|---|---|---|
| 1 | Overdue status and the one status rule | strongest (money logic, touches 3a) |
| 2 | Lease late-fee settings (columns, create, edit, audit) | standard |
| 3 | Late-fee lines and the daily overdue job | strongest (money logic) |
| 4 | Waive a late fee | standard |
| 5 | Tenant payment events | strongest (allocation change) |
| 6 | Lease account, tenant lease and lease create pages | standard (UI) |
| 7 | Payment history on the tenant page | cheap |
| 8 | Collections dashboard | standard |
| 9 | Ledger invariants, route inventory, final verification | standard |

---

### Task 1: Overdue status and the one status rule

**Files:**
- Create: `tests/Unit/Billing/InvoiceStatusTest.php`, `tests/Feature/Billing/OverdueStatusTest.php`
- Modify: `app/Modules/Billing/Enums/InvoiceStatus.php`, `app/Modules/Billing/Models/Invoice.php`, `app/Modules/Billing/Actions/IssueInvoice.php`, `app/Modules/Billing/Actions/GenerateInvoices.php`, `app/Modules/Payments/Allocation/AllocateLeasePayments.php`, `app/Modules/Payments/Queries/LeaseAccountSummary.php`, `tests/Concerns/AssertsLedgerInvariants.php`, `tests/Feature/Payments/LedgerInvariantTest.php`, `resources/js/types/billing.ts`, `resources/js/lib/billing.ts`
- Modify (existing assertions that now read `overdue`, listed in Step 5): `tests/Feature/Billing/GenerateInvoicesTest.php`, `tests/Feature/Billing/InvoiceHttpTest.php`, `tests/Feature/Billing/OneOffAndVoidTest.php`, `tests/Feature/Payments/AllocationTest.php`, `tests/Feature/Payments/LeaseAccountPageTest.php`
- Test: the two new files, then `tests/Feature/Billing tests/Feature/Payments`

**Interfaces:**
- Consumes: `BusinessDate::today()`, `Invoice::syncPaid()` callers (`AllocateLeasePayments`, `ReversePayment`), `IssueInvoice`.
- Produces:
  - `InvoiceStatus::Overdue` (`'overdue'`, label `Overdue`)
  - `InvoiceStatus::for(int $paid, int $total, CarbonImmutable $dueOn, CarbonImmutable $today): InvoiceStatus` (never returns `Void`)
  - `InvoiceStatus::unpaidValues(): list<string>` = `['open', 'partially_paid', 'overdue']`; `InvoiceStatus::isUnpaid(): bool`
  - `IssueInvoice::handle(..., array $lines, ?CarbonImmutable $today = null)` (status from `InvoiceStatus::for`; `GenerateInvoices` passes its `$today`)
  - `Invoice::refreshStatus(?CarbonImmutable $today = null): void` (recompute from `paid_amount`, `total`, `due_on`; saves; void untouched)
  - `Invoice::syncPaid(?CarbonImmutable $today = null): void` (recompute `paid_amount` from lines, then `refreshStatus`)
  - TS `InvoiceStatus` includes `'overdue'`; badge variant `destructive`

Why issue-time status too: a backdated lease issues invoices that are already past due; computing the status at issue keeps "one rule everywhere" and the lease page honest before the nightly job.

- [ ] **Step 1: Write the failing tests**

Create `tests/Unit/Billing/InvoiceStatusTest.php`:

```php
<?php

namespace Tests\Unit\Billing;

use App\Modules\Billing\Enums\InvoiceStatus;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class InvoiceStatusTest extends TestCase
{
    /**
     * @return array<string, array{int, int, string, string, InvoiceStatus}>
     */
    public static function cases(): array
    {
        return [
            'unpaid, due today' => [0, 1000, '2027-01-15', '2027-01-15', InvoiceStatus::Open],
            'unpaid, due yesterday' => [0, 1000, '2027-01-14', '2027-01-15', InvoiceStatus::Overdue],
            'part paid, not due yet' => [400, 1000, '2027-01-20', '2027-01-15', InvoiceStatus::PartiallyPaid],
            'part paid, past due' => [400, 1000, '2027-01-01', '2027-01-15', InvoiceStatus::Overdue],
            'paid, past due' => [1000, 1000, '2027-01-01', '2027-01-15', InvoiceStatus::Paid],
            'paid early' => [1000, 1000, '2027-02-01', '2027-01-15', InvoiceStatus::Paid],
        ];
    }

    #[DataProvider('cases')]
    public function test_status_follows_the_paid_amount_and_the_due_date(int $paid, int $total, string $dueOn, string $today, InvoiceStatus $expected): void
    {
        // due_on is a UTC-midnight cast date; today is Lagos midnight, like BusinessDate::today().
        $status = InvoiceStatus::for($paid, $total, CarbonImmutable::parse($dueOn, 'UTC'), CarbonImmutable::parse($today, 'Africa/Lagos'));

        $this->assertSame($expected, $status);
    }

    public function test_unpaid_values_are_the_statuses_that_still_expect_money(): void
    {
        $this->assertSame(['open', 'partially_paid', 'overdue'], InvoiceStatus::unpaidValues());
        $this->assertTrue(InvoiceStatus::Overdue->isUnpaid());
        $this->assertTrue(InvoiceStatus::Open->isUnpaid());
        $this->assertFalse(InvoiceStatus::Paid->isUnpaid());
        $this->assertFalse(InvoiceStatus::Void->isUnpaid());
        $this->assertSame('Overdue', InvoiceStatus::Overdue->label());
    }
}
```

Create `tests/Feature/Billing/OverdueStatusTest.php`:

```php
<?php

namespace Tests\Feature\Billing;

use App\Modules\Billing\Accounting\LeaseAccounts;
use App\Modules\Billing\Actions\CreateOneOffCharge;
use App\Modules\Billing\Actions\GenerateInvoices;
use App\Modules\Billing\Actions\VoidInvoice;
use App\Modules\Billing\Enums\InvoiceStatus;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Payments\Actions\RecordOfflinePayment;
use App\Modules\Payments\Actions\ReversePayment;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Queries\LeaseAccountSummary;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\AssertsLedgerInvariants;
use Tests\Concerns\CreatesLandlords;
use Tests\TestCase;

class OverdueStatusTest extends TestCase
{
    use AssertsLedgerInvariants, CreatesLandlords, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-15 10:00:00', 'Africa/Lagos'));
    }

    private function lease(int $leadDays = 0): Lease
    {
        $landlord = $this->createLandlord();
        $landlord->forceFill(['invoice_lead_days' => $leadDays])->save();
        $unit = Unit::factory()->for(Property::factory()->for($landlord))->create();

        return Lease::factory()->for($unit)->for(Tenant::factory()->for($landlord))->create([
            'period' => LeasePeriod::Monthly,
            'rent' => Money::of(10_000_000, 'NGN'),
        ]);
    }

    private function pay(Lease $lease, int $amount): Payment
    {
        return app(RecordOfflinePayment::class)->handle($lease, Money::of($amount, 'NGN'), CarbonImmutable::parse('2027-01-15'), null, null, $lease->tenant->landlord->owner);
    }

    private function january(): Invoice
    {
        return Invoice::query()->where('due_on', '2027-01-01')->firstOrFail();
    }

    public function test_a_past_due_invoice_is_issued_overdue_and_a_future_one_open(): void
    {
        $lease = $this->lease(leadDays: 30);

        app(GenerateInvoices::class)->handle($lease);

        [$january, $february] = Invoice::query()->orderBy('due_on')->get()->all();
        $this->assertSame(InvoiceStatus::Overdue, $january->status);
        $this->assertSame(InvoiceStatus::Open, $february->status);
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_a_due_date_of_today_is_not_overdue_yet(): void
    {
        $lease = $this->lease();

        $charge = app(CreateOneOffCharge::class)->handle($lease, 'Repair', Money::of(5000, 'NGN'), CarbonImmutable::parse('2027-01-15'));

        $this->assertSame(InvoiceStatus::Open, $charge->fresh()?->status);
    }

    public function test_a_charge_due_yesterday_is_overdue_when_issued(): void
    {
        $lease = $this->lease();

        $charge = app(CreateOneOffCharge::class)->handle($lease, 'Repair', Money::of(5000, 'NGN'), CarbonImmutable::parse('2027-01-14'));

        $this->assertSame(InvoiceStatus::Overdue, $charge->fresh()?->status);
    }

    public function test_paying_an_overdue_invoice_makes_it_paid_and_a_reversal_makes_it_overdue_again(): void
    {
        $lease = $this->lease();
        app(GenerateInvoices::class)->handle($lease);

        $payment = $this->pay($lease, 10_000_000);
        $this->assertSame(InvoiceStatus::Paid, $this->january()->status);

        app(ReversePayment::class)->handle($payment, 'Bounced', $lease->tenant->landlord->owner);

        $january = $this->january();
        $this->assertSame(InvoiceStatus::Overdue, $january->status);
        $this->assertTrue($january->paid_amount->isZero());
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_a_part_paid_past_due_invoice_reads_overdue_and_keeps_its_paid_amount(): void
    {
        $lease = $this->lease();
        app(GenerateInvoices::class)->handle($lease);

        $this->pay($lease, 4_000_000);

        $january = $this->january();
        $this->assertSame(InvoiceStatus::Overdue, $january->status);
        $this->assertSame(4_000_000, $january->paid_amount->amount);
        $this->assertSame(6_000_000, app(LeaseAccountSummary::class)->for($lease)['outstanding']->amount);
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_an_overdue_invoice_with_no_payments_can_still_be_voided(): void
    {
        $lease = $this->lease();
        app(GenerateInvoices::class)->handle($lease);

        $voided = app(VoidInvoice::class)->handle($this->january(), $lease->tenant->landlord->owner);

        $this->assertSame(InvoiceStatus::Void, $voided->status);
        $this->assertTrue(app(LeaseAccounts::class)->receivableBalance($lease)->isZero());
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test --env=testing tests/Unit/Billing/InvoiceStatusTest.php tests/Feature/Billing/OverdueStatusTest.php`
Expected: FAIL (`InvoiceStatus::Overdue` / `for()` undefined).

- [ ] **Step 3: Implement the status rule**

Replace `app/Modules/Billing/Enums/InvoiceStatus.php`:

```php
<?php

namespace App\Modules\Billing\Enums;

use Carbon\CarbonImmutable;

enum InvoiceStatus: string
{
    case Open = 'open';
    case PartiallyPaid = 'partially_paid';
    case Paid = 'paid';
    case Overdue = 'overdue';
    case Void = 'void';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Unpaid',
            self::PartiallyPaid => 'Part paid',
            self::Paid => 'Paid',
            self::Overdue => 'Overdue',
            self::Void => 'Void',
        };
    }

    /**
     * The one status rule (pending Margaret, decision 1). Paid when nothing is left; overdue when money is left
     * and today (Lagos) is after the due date, part paid included; else unpaid or part paid. Never Void: only
     * VoidInvoice sets that. Dates compare as Y-m-d strings (due_on is a UTC-midnight cast, today is Lagos).
     */
    public static function for(int $paid, int $total, CarbonImmutable $dueOn, CarbonImmutable $today): self
    {
        return match (true) {
            $paid >= $total => self::Paid,
            $today->toDateString() > $dueOn->toDateString() => self::Overdue,
            $paid === 0 => self::Open,
            default => self::PartiallyPaid,
        };
    }

    /**
     * Statuses that still expect money: allocation targets, outstanding sums and overdue candidates.
     *
     * @return list<string>
     */
    public static function unpaidValues(): array
    {
        return [self::Open->value, self::PartiallyPaid->value, self::Overdue->value];
    }

    public function isUnpaid(): bool
    {
        return in_array($this->value, self::unpaidValues(), true);
    }
}
```

In `app/Modules/Billing/Models/Invoice.php`, add `use App\Support\BusinessDate;` to the imports and replace the whole `syncPaid()` method with:

```php
    /**
     * Recompute paid_amount from the lines, then the status. Void invoices are left alone.
     */
    public function syncPaid(?CarbonImmutable $today = null): void
    {
        if ($this->status === InvoiceStatus::Void) {
            return;
        }

        $paid = (int) InvoiceLine::query()->where('invoice_id', $this->id)->sum('paid_amount');

        $this->paid_amount = Money::of($paid, $this->total->currency);
        $this->refreshStatus($today);
    }

    /**
     * Recompute the status from paid_amount, total and due_on (InvoiceStatus::for) and save. Void stays void.
     */
    public function refreshStatus(?CarbonImmutable $today = null): void
    {
        if ($this->status === InvoiceStatus::Void) {
            return;
        }

        $this->status = InvoiceStatus::for($this->paid_amount->amount, $this->total->amount, $this->due_on, $today ?? BusinessDate::today());
        $this->save();
    }
```

In `app/Modules/Billing/Actions/IssueInvoice.php`, add `use App\Support\BusinessDate;`, then:
- change the signature to `public function handle(Lease $lease, InvoiceKind $kind, ?BillingPeriod $period, CarbonImmutable $dueOn, array $lines, ?CarbonImmutable $today = null): Invoice` (docblock: `@param  CarbonImmutable|null  $today  Lagos today; defaults to BusinessDate::today()`)
- change `return DB::transaction(function () use ($lease, $kind, $period, $dueOn, $lines): Invoice {` to `return DB::transaction(function () use ($lease, $kind, $period, $dueOn, $lines, $today): Invoice {`
- replace

```php
                'status' => InvoiceStatus::Open,
```

with

```php
                // A backdated invoice is already overdue when issued (one status rule everywhere).
                'status' => InvoiceStatus::for(0, $total->amount, $dueOn, $today ?? BusinessDate::today()),
```

In `app/Modules/Billing/Actions/GenerateInvoices.php` pass the run's date through, so a caller-supplied `$today` drives the status too: replace

```php
                $issued[] = $this->issue->handle($lease, InvoiceKind::Period, $period, $period->start, $lines);
```

with

```php
                $issued[] = $this->issue->handle($lease, InvoiceKind::Period, $period, $period->start, $lines, $today);
```

- [ ] **Step 4: Treat overdue as open wherever money is expected**

In `app/Modules/Payments/Allocation/AllocateLeasePayments.php` replace

```php
                ->whereIn('invoices.status', [InvoiceStatus::Open->value, InvoiceStatus::PartiallyPaid->value])
```

with

```php
                ->whereIn('invoices.status', InvoiceStatus::unpaidValues())
```

In `app/Modules/Payments/Queries/LeaseAccountSummary.php` replace

```php
            ->whereIn('status', [InvoiceStatus::Open->value, InvoiceStatus::PartiallyPaid->value])
```

with

```php
            ->whereIn('status', InvoiceStatus::unpaidValues())
```

`VoidInvoice` needs no change (it refuses only `void` and `paid_amount > 0`). `CancelLease` needs no change (it voids every non-void invoice). Confirm nothing else filters on the old pair:

Run: `grep -rnE "InvoiceStatus::(Open|PartiallyPaid)->value|'partially_paid'\]" app`
Expected: no output.

In `tests/Concerns/AssertsLedgerInvariants.php`, add `use App\Support\BusinessDate;` and replace

```php
            ->whereIn('status', ['open', 'partially_paid'])
```

with

```php
            ->whereIn('status', ['open', 'partially_paid', 'overdue'])
```

and replace the status assertion

```php
        $this->assertSame(0, DB::table('invoices')
            ->where('lease_id', $lease->id)
            ->where('status', '!=', 'void')
            ->whereRaw("status <> case when paid_amount = 0 then 'open' when paid_amount = total then 'paid' else 'partially_paid' end")
            ->count(), 'An invoice status disagrees with its paid amount.');
```

with

```php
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
```

In `tests/Feature/Payments/LedgerInvariantTest.php`, method `voidRandomUnpaidInvoice`, replace

```php
        $invoices = Invoice::query()->where('status', 'open')->where('paid_amount', 0)->orderBy('id')->get();
```

with

```php
        $invoices = Invoice::query()->whereIn('status', ['open', 'overdue'])->where('paid_amount', 0)->orderBy('id')->get();
```

- [ ] **Step 5: Update the 3a assertions that now read overdue**

All of these run at 2027-01-15 on invoices due 2027-01-01 that are not fully paid, so the one rule makes them `overdue`:

- `tests/Feature/Billing/GenerateInvoicesTest.php`, `test_annual_lease_gets_one_rent_invoice_posted_to_the_ledger`: `$this->assertSame(InvoiceStatus::Open, $invoice->status);` -> `$this->assertSame(InvoiceStatus::Overdue, $invoice->status);`
- `tests/Feature/Billing/InvoiceHttpTest.php`, `test_another_landlords_owner_is_forbidden`: `$this->assertSame(InvoiceStatus::Open, $invoice->fresh()?->status);` -> `$this->assertSame(InvoiceStatus::Overdue, $invoice->fresh()?->status);`
- `tests/Feature/Billing/OneOffAndVoidTest.php`, `test_invoices_with_payments_or_already_void_cannot_be_voided`: `$this->assertSame(InvoiceStatus::PartiallyPaid, $paid->fresh()?->status);` -> `$this->assertSame(InvoiceStatus::Overdue, $paid->fresh()?->status);`
- `tests/Feature/Payments/AllocationTest.php`, `test_reversal_releases_allocations_and_reapplies_other_credit`: `$this->assertSame(InvoiceStatus::PartiallyPaid, $january->status);` -> `$this->assertSame(InvoiceStatus::Overdue, $january->status);`
- `tests/Feature/Payments/LeaseAccountPageTest.php`, `test_owner_sees_balance_invoices_payments_and_dues`: `->where('invoices.0.status', 'partially_paid')` -> `->where('invoices.0.status', 'overdue')`

Untouched on purpose: `InvoiceHttpTest` `['status' => 'open']` (that charge is due today), `AllocationTest` February/March assertions (not past due), `CancelLeaseTest` raw `partially_paid` row (no write recomputes it).

- [ ] **Step 6: Frontend type and badge**

In `resources/js/types/billing.ts` replace

```ts
export type InvoiceStatus = 'open' | 'partially_paid' | 'paid' | 'void';
```

with

```ts
export type InvoiceStatus =
    | 'open'
    | 'partially_paid'
    | 'paid'
    | 'overdue'
    | 'void';
```

In `resources/js/lib/billing.ts` replace

```ts
    paid: 'default',
    void: 'outline',
```

in `invoiceStatusVariant` with

```ts
    paid: 'default',
    overdue: 'destructive',
    void: 'outline',
```

- [ ] **Step 7: Run tests to verify they pass**

Run: `php artisan test --env=testing tests/Unit/Billing tests/Feature/Billing tests/Feature/Payments tests/Feature/Tenancy`
Expected: PASS. A failure outside the Step 5 list that only differs by `overdue` on an invoice due before the travel date is the same rule: update that assertion to `Overdue` and name it in the commit body. Any other failure is a bug in Steps 3 and 4.

- [ ] **Step 8: Lint, analyse, commit**

```bash
vendor/bin/pint --dirty
vendor/bin/phpstan analyse --memory-limit=1G
npx tsc --noEmit
npx vp check resources/js/types/billing.ts resources/js/lib/billing.ts
git add app/Modules/Billing app/Modules/Payments tests resources/js/types/billing.ts resources/js/lib/billing.ts
git commit -m "feat(billing): overdue status from one rule used on every write"
```

---

### Task 2: Lease late-fee settings (columns, create, edit, audit)

**Files:**
- Create: `database/migrations/2026_12_09_000001_add_late_fee_settings_to_leases_table.php`, `app/Modules/Tenancy/Enums/LateFeeType.php`, `app/Modules/Tenancy/Data/LateFeeSettings.php`, `app/Modules/Tenancy/Rules/LateFeePercent.php`, `app/Modules/Tenancy/Http/Requests/LateFeeRules.php`, `app/Modules/Tenancy/Http/Requests/LateFeeRequest.php`, `app/Modules/Tenancy/Actions/UpdateLateFee.php`, `app/Modules/Tenancy/Http/Controllers/LeaseLateFeeController.php`, `tests/Unit/Tenancy/LateFeeSettingsTest.php`, `tests/Feature/Tenancy/LateFeeSettingsTest.php`
- Modify: `app/Modules/Tenancy/Models/Lease.php`, `app/Modules/Tenancy/Actions/CreateLease.php`, `app/Modules/Tenancy/Http/Requests/LeaseRequest.php`, `app/Modules/Tenancy/Http/Controllers/LeaseController.php`, `app/Modules/Tenancy/Policies/LeasePolicy.php`, `app/Modules/Tenancy/routes.php`
- Test: the two new files, `tests/Feature/Tenancy`

**Interfaces:**
- Consumes: `Money::fromDecimal()`, `MoneyAmount`, `AuditLogger`, `ManagerAudit`, `LandlordAccess`, `App\Support\LeaseCancelledException`.
- Produces:
  - Columns `leases.late_fee_type` (default `none`), `late_fee_value` (nullable bigint), `late_fee_grace_days` (smallint, default 0), `late_fee_recurring` (bool, default false) with CHECKs.
  - `LateFeeType::{None,Flat,Percent}`, `label()`, `options()`.
  - `LateFeeSettings(LateFeeType $type, ?int $value, int $graceDays, bool $recurring)`; `none()`, `fromLease(Lease)`, `fromInput(array $validated, string $currency)`, `percentToBps(string)`, `bpsToPercent(int)`, `isOn()`, `equals()`, `toAttributes()`, `toAudit()`, `toProps(string $currency)`; constants `MAX_GRACE_DAYS = 60`, `MAX_PERCENT_BPS = 10_000`.
  - `Lease::lateFee(): LateFeeSettings`; casts `late_fee_type` (enum), `late_fee_value`, `late_fee_grace_days`, `late_fee_recurring`.
  - `CreateLease::handle(..., BillingStart $billingStart = BillingStart::LeaseStart, ?LateFeeSettings $lateFee = null)`.
  - `LateFeeRules::rules(bool $typeRequired): array<string, list<mixed>>`, `LateFeeRules::messages()`; input names `late_fee_type`, `late_fee_amount`, `late_fee_percent`, `late_fee_grace_days`, `late_fee_recurring`.
  - `LeasePolicy::manageLateFee(User, Lease)`; `UpdateLateFee::handle(Lease, LateFeeSettings): array{LateFeeSettings, LateFeeSettings}`.
  - Route `PUT leases/{lease}/late-fee` -> `leases.late-fee.update`; audit `lease.late_fee_changed`.
  - `leases/create` props `lateFeeTypes` and `canSetLateFee`; `lease.created` audit `after.late_fee`.

- [ ] **Step 1: Write the failing tests**

Create `tests/Unit/Tenancy/LateFeeSettingsTest.php`:

```php
<?php

namespace Tests\Unit\Tenancy;

use App\Modules\Tenancy\Data\LateFeeSettings;
use App\Modules\Tenancy\Enums\LateFeeType;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class LateFeeSettingsTest extends TestCase
{
    public function test_percentages_become_basis_points_without_floats(): void
    {
        $this->assertSame(525, LateFeeSettings::percentToBps('5.25'));
        $this->assertSame(550, LateFeeSettings::percentToBps('5.5'));
        $this->assertSame(500, LateFeeSettings::percentToBps('5'));
        $this->assertSame(1, LateFeeSettings::percentToBps('0.01'));
        $this->assertSame(10_000, LateFeeSettings::percentToBps('100'));
        $this->assertSame(29, LateFeeSettings::percentToBps('0.29'));
    }

    public function test_bad_percentages_are_rejected(): void
    {
        foreach (['5.255', '-1', '1,5', 'abc', '', '1000'] as $input) {
            try {
                LateFeeSettings::percentToBps($input);
                $this->fail("Accepted [{$input}].");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_basis_points_read_back_as_short_percentages(): void
    {
        $this->assertSame('5.25', LateFeeSettings::bpsToPercent(525));
        $this->assertSame('5.5', LateFeeSettings::bpsToPercent(550));
        $this->assertSame('5', LateFeeSettings::bpsToPercent(500));
        $this->assertSame('0.01', LateFeeSettings::bpsToPercent(1));
        $this->assertSame('100', LateFeeSettings::bpsToPercent(10_000));
    }

    public function test_input_is_parsed_per_type(): void
    {
        $flat = LateFeeSettings::fromInput(['late_fee_type' => 'flat', 'late_fee_amount' => '5,000', 'late_fee_grace_days' => '3', 'late_fee_recurring' => '1'], 'NGN');
        $percent = LateFeeSettings::fromInput(['late_fee_type' => 'percent', 'late_fee_percent' => '5.25'], 'NGN');

        $this->assertEquals(new LateFeeSettings(LateFeeType::Flat, 500_000, 3, true), $flat);
        $this->assertEquals(new LateFeeSettings(LateFeeType::Percent, 525, 0, false), $percent);
        $this->assertTrue(LateFeeSettings::fromInput([], 'NGN')->equals(LateFeeSettings::none()));
        $this->assertTrue(LateFeeSettings::fromInput(['late_fee_type' => 'none', 'late_fee_grace_days' => '9'], 'NGN')->equals(LateFeeSettings::none()));
        $this->assertFalse($flat->equals($percent));
    }

    public function test_props_and_audit_shapes(): void
    {
        $flat = new LateFeeSettings(LateFeeType::Flat, 500_000, 3, true);
        $props = $flat->toProps('NGN');

        $this->assertSame('flat', $props['type']);
        $this->assertSame('Fixed amount', $props['type_label']);
        $this->assertSame(500_000, $props['amount']?->amount);
        $this->assertSame('5000.00', $props['amount_input']);
        $this->assertNull($props['percent']);
        $this->assertSame(['type' => 'flat', 'value' => 500_000, 'grace_days' => 3, 'recurring' => true], $flat->toAudit());
        $this->assertSame('5.25', (new LateFeeSettings(LateFeeType::Percent, 525, 0, false))->toProps('NGN')['percent']);
    }

    public function test_inconsistent_settings_cannot_be_built(): void
    {
        $invalid = [
            fn () => new LateFeeSettings(LateFeeType::None, 100, 0, false),
            fn () => new LateFeeSettings(LateFeeType::None, null, 3, false),
            fn () => new LateFeeSettings(LateFeeType::Flat, null, 0, false),
            fn () => new LateFeeSettings(LateFeeType::Flat, 0, 0, false),
            fn () => new LateFeeSettings(LateFeeType::Percent, 10_001, 0, false),
            fn () => new LateFeeSettings(LateFeeType::Flat, 100, 61, false),
            fn () => new LateFeeSettings(LateFeeType::Flat, 100, -1, false),
        ];

        foreach ($invalid as $i => $build) {
            try {
                $build();
                $this->fail("Case {$i} was accepted.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
```

Create `tests/Feature/Tenancy/LateFeeSettingsTest.php`:

```php
<?php

namespace Tests\Feature\Tenancy;

use App\Models\User;
use App\Modules\Admin\Models\AuditLog;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\ManagerScope;
use App\Modules\Portfolio\Models\Landlord;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Enums\LateFeeType;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\CreatesLandlords;
use Tests\Concerns\CreatesManagers;
use Tests\TestCase;

class LateFeeSettingsTest extends TestCase
{
    use CreatesLandlords, CreatesManagers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-15 10:00:00', 'Africa/Lagos'));
    }

    /**
     * @return array{Landlord, Unit, Tenant}
     */
    private function portfolio(): array
    {
        $landlord = $this->createLandlord();
        $unit = Unit::factory()->for(Property::factory()->for($landlord))->create();

        return [$landlord, $unit, Tenant::factory()->for($landlord)->create()];
    }

    /**
     * An upcoming lease, so no billing choice is needed.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(Unit $unit, Tenant $tenant, array $overrides = []): array
    {
        return array_merge([
            'unit_id' => $unit->id,
            'tenant_id' => $tenant->id,
            'starts_on' => '2027-02-01',
            'ends_on' => '2028-01-31',
            'period' => 'monthly',
            'rent' => '100,000',
        ], $overrides);
    }

    /**
     * @param  list<LandlordPermission>  $permissions
     * @param  list<Property>  $properties
     */
    private function manager(Landlord $landlord, array $permissions, array $properties = []): User
    {
        $scope = $properties === [] ? ManagerScope::All : ManagerScope::Selected;

        return $this->createManager($landlord, $scope, $permissions, $properties)->manager;
    }

    private function lease(Landlord $landlord, ?Property $property = null): Lease
    {
        $property ??= Property::factory()->for($landlord)->create();

        return Lease::factory()->for(Unit::factory()->for($property))->create();
    }

    public function test_a_lease_has_no_late_fee_unless_one_is_set(): void
    {
        [$landlord, $unit, $tenant] = $this->portfolio();

        $this->actingAs($landlord->owner)->post(route('leases.store'), $this->payload($unit, $tenant))->assertSessionHasNoErrors();

        $lease = Lease::query()->firstOrFail();
        $this->assertSame(LateFeeType::None, $lease->late_fee_type);
        $this->assertNull($lease->late_fee_value);
        $this->assertSame(0, $lease->late_fee_grace_days);
        $this->assertFalse($lease->late_fee_recurring);
        $this->assertFalse($lease->lateFee()->isOn());
    }

    public function test_a_flat_late_fee_is_set_when_creating_a_lease_and_audited(): void
    {
        [$landlord, $unit, $tenant] = $this->portfolio();
        $manager = $this->manager($landlord, [LandlordPermission::TenantsView, LandlordPermission::LeasesManage, LandlordPermission::ChargesManage]);

        $this->actingAs($manager)->post(route('leases.store'), $this->payload($unit, $tenant, [
            'late_fee_type' => 'flat',
            'late_fee_amount' => '5,000',
            'late_fee_grace_days' => '3',
            'late_fee_recurring' => '1',
        ]))->assertSessionHasNoErrors();

        $lease = Lease::query()->firstOrFail();
        $this->assertSame(LateFeeType::Flat, $lease->late_fee_type);
        $this->assertSame(500_000, $lease->late_fee_value);
        $this->assertSame(3, $lease->late_fee_grace_days);
        $this->assertTrue($lease->late_fee_recurring);
        $log = AuditLog::query()->where('action', 'lease.created')->firstOrFail();
        $this->assertSame(['type' => 'flat', 'value' => 500_000, 'grace_days' => 3, 'recurring' => true], $log->after['late_fee'] ?? null);
    }

    public function test_a_percentage_is_stored_as_basis_points(): void
    {
        [$landlord, $unit, $tenant] = $this->portfolio();

        $this->actingAs($landlord->owner)->post(route('leases.store'), $this->payload($unit, $tenant, [
            'late_fee_type' => 'percent',
            'late_fee_percent' => '5.25',
        ]))->assertSessionHasNoErrors();

        $lease = Lease::query()->firstOrFail();
        $this->assertSame(LateFeeType::Percent, $lease->late_fee_type);
        $this->assertSame(525, $lease->late_fee_value);
        // Owners skip ManagerAudit, but a late fee set at creation is still a recorded money setting.
        $log = AuditLog::query()->where('action', 'lease.late_fee_changed')->firstOrFail();
        $this->assertSame($landlord->owner->id, $log->actor_user_id);
        $this->assertSame(['type' => 'percent', 'value' => 525, 'grace_days' => 0, 'recurring' => false], $log->after);
    }

    public function test_invalid_late_fee_input_is_rejected(): void
    {
        [$landlord, $unit, $tenant] = $this->portfolio();
        $cases = [
            [['late_fee_type' => 'flat'], 'late_fee_amount', 'Enter the late fee amount.'],
            [['late_fee_type' => 'flat', 'late_fee_amount' => '0'], 'late_fee_amount', 'Late fee must be more than zero.'],
            [['late_fee_type' => 'percent'], 'late_fee_percent', 'Enter the late fee percentage.'],
            [['late_fee_type' => 'percent', 'late_fee_percent' => '100.01'], 'late_fee_percent', 'The percentage must be more than 0 and at most 100.'],
            [['late_fee_type' => 'percent', 'late_fee_percent' => '0'], 'late_fee_percent', 'The percentage must be more than 0 and at most 100.'],
            [['late_fee_type' => 'percent', 'late_fee_percent' => '5.255'], 'late_fee_percent', 'Enter a percentage with up to 2 decimals, e.g. 5 or 5.25.'],
            [['late_fee_type' => 'flat', 'late_fee_amount' => '5,000', 'late_fee_grace_days' => '61'], 'late_fee_grace_days', 'Grace days can be at most 60.'],
        ];

        foreach ($cases as [$input, $field, $message]) {
            $this->actingAs($landlord->owner)->post(route('leases.store'), $this->payload($unit, $tenant, $input))
                ->assertSessionHasErrors([$field => $message]);
        }

        $this->actingAs($landlord->owner)->post(route('leases.store'), $this->payload($unit, $tenant, ['late_fee_type' => 'weekly']))
            ->assertSessionHasErrors('late_fee_type');
        $this->assertSame(0, Lease::count());
    }

    public function test_setting_a_late_fee_on_create_needs_charges_manage(): void
    {
        [$landlord, $unit, $tenant] = $this->portfolio();
        $manager = $this->manager($landlord, [LandlordPermission::TenantsView, LandlordPermission::LeasesManage]);

        $this->actingAs($manager)->get(route('leases.create'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('canSetLateFee', false)->has('lateFeeTypes', 3));
        $this->actingAs($landlord->owner)->get(route('leases.create'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('canSetLateFee', true)->where('lateFeeTypes.1.value', 'flat'));

        $this->actingAs($manager)->post(route('leases.store'), $this->payload($unit, $tenant, ['late_fee_type' => 'flat', 'late_fee_amount' => '5,000']))
            ->assertSessionHasErrors(['late_fee_type' => 'You need permission to manage charges to set a late fee.']);
        $this->assertSame(0, Lease::count());

        $this->actingAs($manager)->post(route('leases.store'), $this->payload($unit, $tenant, ['late_fee_type' => 'none']))
            ->assertSessionHasNoErrors();
        $this->assertSame(1, Lease::count());
    }

    public function test_owner_changes_the_late_fee_and_it_is_audited_once(): void
    {
        [$landlord] = $this->portfolio();
        $lease = $this->lease($landlord);
        $input = ['late_fee_type' => 'percent', 'late_fee_percent' => '5', 'late_fee_grace_days' => '0', 'late_fee_recurring' => '0'];

        $this->actingAs($landlord->owner)->put(route('leases.late-fee.update', $lease), $input)->assertSessionHasNoErrors();
        $this->actingAs($landlord->owner)->put(route('leases.late-fee.update', $lease), $input)->assertSessionHasNoErrors();

        $lease->refresh();
        $this->assertSame(LateFeeType::Percent, $lease->late_fee_type);
        $this->assertSame(500, $lease->late_fee_value);
        $logs = AuditLog::query()->where('action', 'lease.late_fee_changed')->get();
        $this->assertCount(1, $logs);
        $this->assertSame(['type' => 'none', 'value' => null, 'grace_days' => 0, 'recurring' => false], $logs[0]->before);
        $this->assertSame(['type' => 'percent', 'value' => 500, 'grace_days' => 0, 'recurring' => false], $logs[0]->after);
        $this->assertSame($landlord->owner->id, $logs[0]->actor_user_id);
        $this->assertSame($landlord->id, $logs[0]->landlord_id);
    }

    public function test_turning_the_late_fee_off_clears_amount_grace_and_repeat(): void
    {
        [$landlord] = $this->portfolio();
        $lease = $this->lease($landlord);
        $lease->forceFill(['late_fee_type' => LateFeeType::Flat, 'late_fee_value' => 500_000, 'late_fee_grace_days' => 5, 'late_fee_recurring' => true])->save();

        $this->actingAs($landlord->owner)->put(route('leases.late-fee.update', $lease), ['late_fee_type' => 'none', 'late_fee_grace_days' => '5'])
            ->assertSessionHasNoErrors();

        $lease->refresh();
        $this->assertSame(LateFeeType::None, $lease->late_fee_type);
        $this->assertNull($lease->late_fee_value);
        $this->assertSame(0, $lease->late_fee_grace_days);
        $this->assertFalse($lease->late_fee_recurring);
    }

    public function test_editing_needs_leases_manage_and_charges_manage_in_scope(): void
    {
        [$landlord] = $this->portfolio();
        $propertyA = Property::factory()->for($landlord)->create();
        $propertyB = Property::factory()->for($landlord)->create();
        $lease = $this->lease($landlord, $propertyA);
        $input = ['late_fee_type' => 'flat', 'late_fee_amount' => '1,000'];
        $both = [LandlordPermission::TenantsView, LandlordPermission::LeasesManage, LandlordPermission::ChargesManage];

        foreach ([
            $this->manager($landlord, [LandlordPermission::TenantsView, LandlordPermission::LeasesManage]),
            $this->manager($landlord, [LandlordPermission::TenantsView, LandlordPermission::ChargesManage]),
            $this->manager($landlord, $both, [$propertyB]),
        ] as $denied) {
            $this->actingAs($denied)->put(route('leases.late-fee.update', $lease), $input)->assertForbidden();
        }

        $this->actingAs($this->manager($landlord, $both, [$propertyA]))->put(route('leases.late-fee.update', $lease), $input)
            ->assertSessionHasNoErrors();
        $this->assertSame(100_000, $lease->fresh()?->late_fee_value);
        $this->actingAs($this->createLandlord()->owner)->put(route('leases.late-fee.update', $lease), $input)->assertForbidden();
    }

    public function test_a_cancelled_lease_keeps_its_settings(): void
    {
        [$landlord] = $this->portfolio();
        $lease = $this->lease($landlord);
        $lease->forceFill(['terminated_on' => '2026-12-31', 'status' => 'ended'])->save();

        $this->actingAs($landlord->owner)->put(route('leases.late-fee.update', $lease), ['late_fee_type' => 'flat', 'late_fee_amount' => '1,000'])
            ->assertForbidden();
        $this->assertSame(LateFeeType::None, $lease->fresh()?->late_fee_type);
    }

    public function test_the_database_rejects_inconsistent_settings(): void
    {
        [$landlord] = $this->portfolio();
        $lease = $this->lease($landlord);
        $bad = [
            ['late_fee_type' => 'flat', 'late_fee_value' => null],
            ['late_fee_type' => 'none', 'late_fee_value' => 100],
            ['late_fee_type' => 'percent', 'late_fee_value' => 10_001],
            ['late_fee_type' => 'flat', 'late_fee_value' => 0],
            ['late_fee_type' => 'weekly', 'late_fee_value' => 100],
            ['late_fee_grace_days' => 61],
        ];

        foreach ($bad as $values) {
            try {
                // A savepoint per attempt so one rejected statement does not abort the test transaction.
                DB::transaction(fn () => DB::table('leases')->where('id', $lease->id)->update($values));
                $this->fail('Accepted '.json_encode($values));
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test --env=testing tests/Unit/Tenancy/LateFeeSettingsTest.php tests/Feature/Tenancy/LateFeeSettingsTest.php`
Expected: FAIL (classes, columns and route missing).

- [ ] **Step 3: Migration**

Create `database/migrations/2026_12_09_000001_add_late_fee_settings_to_leases_table.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leases', function (Blueprint $table) {
            // Off by default: no platform default amount until Margaret decides one.
            $table->string('late_fee_type', 10)->default('none');
            // Kobo for flat, basis points for percent, null for none.
            $table->bigInteger('late_fee_value')->nullable();
            $table->smallInteger('late_fee_grace_days')->default(0);
            $table->boolean('late_fee_recurring')->default(false);
        });

        DB::statement("ALTER TABLE leases ADD CONSTRAINT leases_late_fee_type_check CHECK (late_fee_type IN ('none', 'flat', 'percent'))");
        DB::statement("ALTER TABLE leases ADD CONSTRAINT leases_late_fee_value_check CHECK ((late_fee_type = 'none') = (late_fee_value IS NULL) AND (late_fee_value IS NULL OR late_fee_value > 0) AND (late_fee_type <> 'percent' OR late_fee_value <= 10000))");
        DB::statement('ALTER TABLE leases ADD CONSTRAINT leases_late_fee_grace_days_check CHECK (late_fee_grace_days BETWEEN 0 AND 60)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE leases DROP CONSTRAINT IF EXISTS leases_late_fee_grace_days_check');
        DB::statement('ALTER TABLE leases DROP CONSTRAINT IF EXISTS leases_late_fee_value_check');
        DB::statement('ALTER TABLE leases DROP CONSTRAINT IF EXISTS leases_late_fee_type_check');

        Schema::table('leases', function (Blueprint $table) {
            $table->dropColumn(['late_fee_type', 'late_fee_value', 'late_fee_grace_days', 'late_fee_recurring']);
        });
    }
};
```

- [ ] **Step 4: Enum, settings object, percent rule**

Create `app/Modules/Tenancy/Enums/LateFeeType.php`:

```php
<?php

namespace App\Modules\Tenancy\Enums;

enum LateFeeType: string
{
    case None = 'none';
    case Flat = 'flat';
    case Percent = 'percent';

    public function label(): string
    {
        return match ($this) {
            self::None => 'No late fee',
            self::Flat => 'Fixed amount',
            self::Percent => 'Percentage of unpaid rent and dues',
        };
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $type) => ['value' => $type->value, 'label' => $type->label()], self::cases());
    }
}
```

Create `app/Modules/Tenancy/Data/LateFeeSettings.php`:

```php
<?php

namespace App\Modules\Tenancy\Data;

use App\Modules\Tenancy\Enums\LateFeeType;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Money;
use InvalidArgumentException;

/**
 * A lease's late-fee settings (pending Margaret, decision 2). value is kobo for flat, basis points for percent
 * (525 = 5.25%), null for none. "None" always means no amount, no grace days and no repeat.
 */
final readonly class LateFeeSettings
{
    public const MAX_GRACE_DAYS = 60;

    public const MAX_PERCENT_BPS = 10_000;

    public function __construct(
        public LateFeeType $type,
        public ?int $value,
        public int $graceDays,
        public bool $recurring,
    ) {
        if ($type === LateFeeType::None) {
            if ($value !== null || $graceDays !== 0 || $recurring) {
                throw new InvalidArgumentException('No late fee means no amount, grace days or repeat.');
            }

            return;
        }

        if ($value === null || $value <= 0) {
            throw new InvalidArgumentException('A late fee needs an amount above zero.');
        }

        if ($type === LateFeeType::Percent && $value > self::MAX_PERCENT_BPS) {
            throw new InvalidArgumentException('A late fee cannot be more than 100%.');
        }

        if ($type === LateFeeType::Flat && $value > Money::MAX_INPUT_AMOUNT) {
            throw new InvalidArgumentException('The late fee is too large.');
        }

        if ($graceDays < 0 || $graceDays > self::MAX_GRACE_DAYS) {
            throw new InvalidArgumentException('Grace days must be between 0 and 60.');
        }
    }

    public static function none(): self
    {
        return new self(LateFeeType::None, null, 0, false);
    }

    public static function fromLease(Lease $lease): self
    {
        return new self($lease->late_fee_type, $lease->late_fee_value, $lease->late_fee_grace_days, $lease->late_fee_recurring);
    }

    /**
     * From validated input (LateFeeRules). A missing or "none" type means no late fee; other fields are ignored then.
     *
     * @param  array<string, mixed>  $input
     */
    public static function fromInput(array $input, string $currency): self
    {
        $type = LateFeeType::tryFrom(is_string($input['late_fee_type'] ?? null) ? $input['late_fee_type'] : '') ?? LateFeeType::None;
        $grace = is_numeric($input['late_fee_grace_days'] ?? null) ? (int) $input['late_fee_grace_days'] : 0;
        $recurring = filter_var($input['late_fee_recurring'] ?? false, FILTER_VALIDATE_BOOLEAN);

        return match ($type) {
            LateFeeType::None => self::none(),
            LateFeeType::Flat => new self($type, Money::fromDecimal((string) ($input['late_fee_amount'] ?? ''), $currency)->amount, $grace, $recurring),
            LateFeeType::Percent => new self($type, self::percentToBps((string) ($input['late_fee_percent'] ?? '')), $grace, $recurring),
        };
    }

    /**
     * "5.25" => 525. At most 3 integer digits and 2 decimals; parsed as strings, never floats.
     */
    public static function percentToBps(string $percent): int
    {
        if (preg_match('/^(\d{1,3})(?:\.(\d{1,2}))?\z/', trim($percent), $matches) !== 1) {
            throw new InvalidArgumentException("Invalid percentage [{$percent}].");
        }

        return ((int) $matches[1]) * 100 + (int) str_pad($matches[2] ?? '', 2, '0');
    }

    /**
     * 525 => "5.25", 550 => "5.5", 500 => "5".
     */
    public static function bpsToPercent(int $bps): string
    {
        $whole = intdiv($bps, 100);
        $fraction = rtrim(str_pad((string) ($bps % 100), 2, '0', STR_PAD_LEFT), '0');

        return $fraction === '' ? (string) $whole : "{$whole}.{$fraction}";
    }

    public function isOn(): bool
    {
        return $this->type !== LateFeeType::None;
    }

    public function equals(self $other): bool
    {
        return $this->toAudit() === $other->toAudit();
    }

    /**
     * @return array{late_fee_type: LateFeeType, late_fee_value: int|null, late_fee_grace_days: int, late_fee_recurring: bool}
     */
    public function toAttributes(): array
    {
        return [
            'late_fee_type' => $this->type,
            'late_fee_value' => $this->value,
            'late_fee_grace_days' => $this->graceDays,
            'late_fee_recurring' => $this->recurring,
        ];
    }

    /**
     * @return array{type: string, value: int|null, grace_days: int, recurring: bool}
     */
    public function toAudit(): array
    {
        return [
            'type' => $this->type->value,
            'value' => $this->value,
            'grace_days' => $this->graceDays,
            'recurring' => $this->recurring,
        ];
    }

    /**
     * Page props. $currency is the lease's rent currency.
     *
     * @return array{type: string, type_label: string, amount: Money|null, amount_input: string|null, percent: string|null, grace_days: int, recurring: bool}
     */
    public function toProps(string $currency): array
    {
        $flat = $this->type === LateFeeType::Flat ? Money::of((int) $this->value, $currency) : null;

        return [
            'type' => $this->type->value,
            'type_label' => $this->type->label(),
            'amount' => $flat,
            'amount_input' => $flat?->toDecimalString(),
            'percent' => $this->type === LateFeeType::Percent ? self::bpsToPercent((int) $this->value) : null,
            'grace_days' => $this->graceDays,
            'recurring' => $this->recurring,
        ];
    }
}
```

Create `app/Modules/Tenancy/Rules/LateFeePercent.php`:

```php
<?php

namespace App\Modules\Tenancy\Rules;

use App\Modules\Tenancy\Data\LateFeeSettings;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use InvalidArgumentException;

/**
 * A late-fee percentage typed by a user: more than 0, at most 100, up to 2 decimals (5 or 5.25).
 */
final class LateFeePercent implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        try {
            $bps = LateFeeSettings::percentToBps(is_string($value) || is_int($value) ? (string) $value : '');
        } catch (InvalidArgumentException) {
            $fail('Enter a percentage with up to 2 decimals, e.g. 5 or 5.25.');

            return;
        }

        if ($bps <= 0 || $bps > LateFeeSettings::MAX_PERCENT_BPS) {
            $fail('The percentage must be more than 0 and at most 100.');
        }
    }
}
```

- [ ] **Step 5: Lease model and CreateLease**

In `app/Modules/Tenancy/Models/Lease.php`:
- add imports `use App\Modules\Tenancy\Data\LateFeeSettings;` and `use App\Modules\Tenancy\Enums\LateFeeType;`
- add to the class docblock, after `@property CarbonImmutable $billing_starts_on`:

```php
 * @property LateFeeType $late_fee_type
 * @property int|null $late_fee_value
 * @property int $late_fee_grace_days
 * @property bool $late_fee_recurring
```

- add after `protected $fillable = [...]`:

```php
    /**
     * Column defaults, so a lease built in memory reads "no late fee" before it is saved and refreshed.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'late_fee_type' => 'none',
        'late_fee_grace_days' => 0,
        'late_fee_recurring' => false,
    ];
```

- add to `casts()` after `'billing_starts_on' => 'immutable_date',`:

```php
            'late_fee_type' => LateFeeType::class,
            'late_fee_value' => 'integer',
            'late_fee_grace_days' => 'integer',
            'late_fee_recurring' => 'boolean',
```

- add after `lastDay()`:

```php
    public function lateFee(): LateFeeSettings
    {
        return LateFeeSettings::fromLease($this);
    }
```

In `app/Modules/Tenancy/Actions/CreateLease.php`:
- add `use App\Modules\Tenancy\Data\LateFeeSettings;`
- add the docblock line ` * @param  LateFeeSettings|null  $lateFee  Off when null (pending Margaret, decision 2).` under the `$billingStart` param description
- change the signature's last parameter line `BillingStart $billingStart = BillingStart::LeaseStart,` to

```php
        BillingStart $billingStart = BillingStart::LeaseStart,
        ?LateFeeSettings $lateFee = null,
```

- change `return DB::transaction(function () use ($unit, $tenant, $startsOn, $endsOn, $period, $rent, $billingStart) {` to

```php
        return DB::transaction(function () use ($unit, $tenant, $startsOn, $endsOn, $period, $rent, $billingStart, $lateFee) {
```

- replace

```php
                'billing_starts_on' => $billingStartsOn,
            ]);
```

with

```php
                'billing_starts_on' => $billingStartsOn,
                ...($lateFee ?? LateFeeSettings::none())->toAttributes(),
            ]);
```

- [ ] **Step 6: Validation rules, lease create request and controller**

Create `app/Modules/Tenancy/Http/Requests/LateFeeRules.php`:

```php
<?php

namespace App\Modules\Tenancy\Http\Requests;

use App\Modules\Tenancy\Data\LateFeeSettings;
use App\Modules\Tenancy\Enums\LateFeeType;
use App\Modules\Tenancy\Rules\LateFeePercent;
use App\Support\Rules\MoneyAmount;
use Illuminate\Validation\Rule;

/**
 * Late-fee fields shared by lease creation (optional) and the edit form (type required). Fields that do not
 * belong to the chosen type are excluded, so a stale amount never blocks a percentage.
 */
final class LateFeeRules
{
    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(bool $typeRequired): array
    {
        return [
            'late_fee_type' => [$typeRequired ? 'required' : 'nullable', Rule::enum(LateFeeType::class)],
            'late_fee_amount' => ['exclude_unless:late_fee_type,flat', 'required', 'string', new MoneyAmount('Late fee')],
            'late_fee_percent' => ['exclude_unless:late_fee_type,percent', 'required', 'string', new LateFeePercent],
            'late_fee_grace_days' => ['exclude_if:late_fee_type,none', 'nullable', 'integer', 'min:0', 'max:'.LateFeeSettings::MAX_GRACE_DAYS],
            'late_fee_recurring' => ['exclude_if:late_fee_type,none', 'sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            'late_fee_amount.required' => 'Enter the late fee amount.',
            'late_fee_percent.required' => 'Enter the late fee percentage.',
            'late_fee_grace_days.min' => 'Grace days cannot be negative.',
            'late_fee_grace_days.max' => 'Grace days can be at most 60.',
        ];
    }
}
```

In `app/Modules/Tenancy/Http/Requests/LeaseRequest.php`:
- add imports `use App\Models\User;`, `use App\Modules\Portfolio\Access\LandlordAccess;`, `use App\Modules\Portfolio\Enums\LandlordPermission;`, `use App\Modules\Tenancy\Enums\LateFeeType;`
- change `return [` at the start of `rules()` to `$rules = [` and replace the closing `];` of that array (the line after the `billing_start` rules) with:

```php
        ];

        $lateFee = LateFeeRules::rules(typeRequired: false);
        // A late fee is a charge: setting one needs charges.manage on top of creating leases (decision 2).
        $lateFee['late_fee_type'][] = function (string $attribute, mixed $value, Closure $fail): void {
            if ($value !== null && $value !== LateFeeType::None->value && ! $this->canSetLateFee()) {
                $fail('You need permission to manage charges to set a late fee.');
            }
        };

        return array_merge($rules, $lateFee);
```

- replace `messages()` with:

```php
    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['billing_start.required' => 'Choose which rent periods to bill.', ...LateFeeRules::messages()];
    }

    private function canSetLateFee(): bool
    {
        $user = $this->user();

        return $user instanceof User
            && app(LandlordAccess::class)->forUser($user)?->grants(LandlordPermission::ChargesManage) === true;
    }
```

In `app/Modules/Tenancy/Http/Controllers/LeaseController.php`:
- add imports `use App\Modules\Portfolio\Enums\LandlordPermission;`, `use App\Modules\Tenancy\Data\LateFeeSettings;`, `use App\Modules\Tenancy\Enums\LateFeeType;`
- in `create()`, replace `'billingStarts' => BillingStart::options(),` with

```php
            'billingStarts' => BillingStart::options(),
            'lateFeeTypes' => LateFeeType::options(),
            'canSetLateFee' => $scope->grants(LandlordPermission::ChargesManage),
```

- in `store()`, replace

```php
                $request->enum('billing_start', BillingStart::class) ?? BillingStart::LeaseStart,
            );
```

with

```php
                $request->enum('billing_start', BillingStart::class) ?? BillingStart::LeaseStart,
                LateFeeSettings::fromInput($data, $landlord->currency),
            );
```

- in the `lease.created` audit `after` array, add after `'currency' => $lease->rent->currency,`:

```php
            'late_fee' => $lease->lateFee()->toAudit(),
```

- `lease.created` goes through `ManagerAudit` (managers only), but a late fee is a money setting audited for owners too. Add `use App\Modules\Admin\Audit\AuditLogger;` and `use App\Modules\Tenancy\Data\LateFeeSettings;` (already added above) and, in `store()` right after the `lease.created` audit call, add:

```php
        if ($lease->lateFee()->isOn()) {
            app(AuditLogger::class)->record('lease.late_fee_changed', $lease, LateFeeSettings::none()->toAudit(), $lease->lateFee()->toAudit(), $lease->landlord_id);
        }
```

- [ ] **Step 7: Policy, action, edit request, controller, route**

In `app/Modules/Tenancy/Policies/LeasePolicy.php` add:

```php
    /**
     * Late fees are charges on the lease: the lease power plus the charge power (pending Margaret, decision 2).
     * A cancelled lease has nothing left to charge.
     */
    public function manageLateFee(User $user, Lease $lease): bool
    {
        $scope = $this->access->forUser($user);

        return ! $lease->isCancelled()
            && $scope !== null
            && $scope->grants(LandlordPermission::TenantsView)
            && $scope->grants(LandlordPermission::LeasesManage)
            && $scope->grants(LandlordPermission::ChargesManage)
            && $scope->includes($lease->landlord_id, $lease->unit->property_id);
    }
```

Create `app/Modules/Tenancy/Http/Requests/LateFeeRequest.php`:

```php
<?php

namespace App\Modules\Tenancy\Http\Requests;

use App\Modules\Tenancy\Models\Lease;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class LateFeeRequest extends FormRequest
{
    public function authorize(): bool
    {
        $lease = $this->route('lease');

        return $lease instanceof Lease && Gate::allows('manageLateFee', $lease);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return LateFeeRules::rules(typeRequired: true);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return LateFeeRules::messages();
    }
}
```

Create `app/Modules/Tenancy/Actions/UpdateLateFee.php`:

```php
<?php

namespace App\Modules\Tenancy\Actions;

use App\Modules\Tenancy\Data\LateFeeSettings;
use App\Modules\Tenancy\Models\Lease;
use App\Support\LeaseCancelledException;
use Illuminate\Support\Facades\DB;

/**
 * Change a lease's late-fee settings. Forward only: fees already on invoices never change; the daily overdue job
 * reads the new settings on its next run.
 */
final class UpdateLateFee
{
    /**
     * @return array{LateFeeSettings, LateFeeSettings} the settings before and after
     */
    public function handle(Lease $lease, LateFeeSettings $settings): array
    {
        return DB::transaction(function () use ($lease, $settings): array {
            // The lease lock the overdue job takes, so a run never reads half-saved settings.
            $locked = Lease::query()->whereKey($lease->id)->lockForUpdate()->firstOrFail();

            if ($locked->isCancelled()) {
                throw new LeaseCancelledException;
            }

            $before = $locked->lateFee();

            if (! $before->equals($settings)) {
                $locked->forceFill($settings->toAttributes())->save();
            }

            $lease->refresh();

            return [$before, $settings];
        });
    }
}
```

Create `app/Modules/Tenancy/Http/Controllers/LeaseLateFeeController.php`:

```php
<?php

namespace App\Modules\Tenancy\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Admin\Audit\AuditLogger;
use App\Modules\Tenancy\Actions\UpdateLateFee;
use App\Modules\Tenancy\Data\LateFeeSettings;
use App\Modules\Tenancy\Http\Requests\LateFeeRequest;
use App\Modules\Tenancy\Models\Lease;
use App\Support\LeaseCancelledException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * Late-fee settings of a lease. Audited for owners and managers alike (money setting, like dues).
 */
class LeaseLateFeeController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function update(LateFeeRequest $request, Lease $lease, UpdateLateFee $updateLateFee): RedirectResponse
    {
        Gate::authorize('manageLateFee', $lease);

        try {
            [$before, $after] = $updateLateFee->handle($lease, LateFeeSettings::fromInput($request->validated(), $lease->rent->currency));
        } catch (LeaseCancelledException $e) {
            return back()->withErrors(['lease' => $e->getMessage()]);
        }

        if ($before->equals($after)) {
            Inertia::flash('toast', ['type' => 'info', 'message' => 'Nothing changed.']);

            return back();
        }

        $this->audit->record('lease.late_fee_changed', $lease, $before->toAudit(), $after->toAudit(), $lease->landlord_id);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Late fee saved. Fees already on invoices do not change.']);

        return back();
    }
}
```

In `app/Modules/Tenancy/routes.php` add `use App\Modules\Tenancy\Http\Controllers\LeaseLateFeeController;` and at the end:

```php
Route::put('leases/{lease}/late-fee', [LeaseLateFeeController::class, 'update'])
    ->whereNumber('lease')
    ->name('leases.late-fee.update');
```

- [ ] **Step 8: Run tests to verify they pass**

Run: `php artisan migrate --env=testing && php artisan test --env=testing tests/Unit/Tenancy tests/Feature/Tenancy tests/Feature/Billing tests/Feature/Payments`
Expected: PASS.

- [ ] **Step 9: Lint, analyse, commit**

```bash
vendor/bin/pint --dirty
vendor/bin/phpstan analyse --memory-limit=1G
php artisan wayfinder:generate --with-form   # generated routes are gitignored; regenerated for Task 6
git add database/migrations/2026_12_09_000001_add_late_fee_settings_to_leases_table.php app/Modules/Tenancy tests/Unit/Tenancy tests/Feature/Tenancy/LateFeeSettingsTest.php
git commit -m "feat(tenancy): per-lease late-fee settings, off by default"
```

---

### Task 3: Late-fee lines and the daily overdue job

**Files:**
- Create: `database/migrations/2026_12_09_000002_add_late_fee_columns_to_invoice_lines_table.php`, `app/Modules/Billing/LateFees/LateFeeRule.php`, `app/Modules/Billing/Actions/AddLateFee.php`, `app/Modules/Billing/Actions/ProcessOverdueInvoices.php`, `app/Modules/Billing/Events/OverdueInvoicesFound.php`, `app/Modules/Billing/Console/MarkOverdueInvoicesCommand.php`, `tests/Feature/Billing/OverdueJobTest.php`, `tests/Feature/Billing/LateFeeTest.php`
- Modify: `app/Modules/Billing/Models/InvoiceLine.php`, `app/Modules/Billing/BillingServiceProvider.php`, `routes/console.php`
- Test: the two new files, `tests/Feature/Billing tests/Feature/Payments`

**Interfaces:**
- Consumes: `InvoiceStatus::for()/unpaidValues()`, `Invoice::refreshStatus()` (Task 1), `Lease::lateFee()`, `LateFeeType`, `UpdateLateFee` (Task 2, tests), `LeaseAccounts`, `PostJournal`, `JournalLine`, `AuditLogger`, `Money::percentageBps()`.
- Produces:
  - Columns `invoice_lines.late_fee_seq` (smallint, set only on `late_fee` lines), `waived_at`, `waived_by_user_id`; unique index `invoice_lines_one_late_fee_per_step`; index `invoices_unpaid_due_on`.
  - `InvoiceLine::$late_fee_seq`, `$waived_at`, `$waived_by_user_id`, `isWaived()`.
  - `LateFeeRule::stepsDue(Lease, Invoice, CarbonImmutable $today): int`, `LateFeeRule::amount(Lease, Invoice): ?Money`, `LateFeeRule::MAX_STEPS = 1200`.
  - `AddLateFee::handle(Lease, Invoice, int $seq, Money $amount, CarbonImmutable $today): InvoiceLine` (caller holds the locks).
  - `ProcessOverdueInvoices::handle(Lease, ?CarbonImmutable $today = null): array{overdue: int, late_fees: int}`.
  - Event `OverdueInvoicesFound(int $leaseId, list<int> $invoiceIds, string $today)`: every overdue invoice of the lease after a run (listeners must be idempotent).
  - Command `invoices:mark-overdue`, output `Marked {n} invoice(s) overdue; added {m} late fee(s); {f} lease(s) failed.`, scheduled 00:15 Lagos, `withoutOverlapping()`.
  - Line names `Late fee` (step 1), `Late fee {n}` (later steps); journal descriptions `Invoice #{id} late fee {n}`.

- [ ] **Step 1: Write the failing tests**

Create `tests/Feature/Billing/OverdueJobTest.php`:

```php
<?php

namespace Tests\Feature\Billing;

use App\Modules\Billing\Actions\CreateOneOffCharge;
use App\Modules\Billing\Actions\GenerateInvoices;
use App\Modules\Billing\Actions\ProcessOverdueInvoices;
use App\Modules\Billing\Actions\VoidInvoice;
use App\Modules\Billing\Enums\InvoiceStatus;
use App\Modules\Billing\Events\OverdueInvoicesFound;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Payments\Actions\RecordOfflinePayment;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use RuntimeException;
use Tests\Concerns\AssertsLedgerInvariants;
use Tests\Concerns\CreatesLandlords;
use Tests\TestCase;

class OverdueJobTest extends TestCase
{
    use AssertsLedgerInvariants, CreatesLandlords, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-01 09:00:00', 'Africa/Lagos'));
    }

    /**
     * Monthly ₦100,000 lease from 2027-01-01 (no lead time) with its due invoices issued.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function lease(array $attributes = []): Lease
    {
        $landlord = $this->createLandlord();
        $landlord->forceFill(['invoice_lead_days' => 0])->save();
        $unit = Unit::factory()->for(Property::factory()->for($landlord))->create();
        $lease = Lease::factory()->for($unit)->for(Tenant::factory()->for($landlord))->create($attributes + [
            'period' => LeasePeriod::Monthly,
            'rent' => Money::of(10_000_000, 'NGN'),
        ]);
        app(GenerateInvoices::class)->handle($lease);

        return $lease;
    }

    private function status(Invoice $invoice): ?InvoiceStatus
    {
        return $invoice->fresh()?->status;
    }

    public function test_the_job_marks_unpaid_invoices_overdue_the_day_after_they_are_due(): void
    {
        $lease = $this->lease();
        $january = Invoice::query()->firstOrFail();
        $this->assertSame(InvoiceStatus::Open, $january->status);

        $this->artisan('invoices:mark-overdue')
            ->expectsOutput('Marked 0 invoice(s) overdue; added 0 late fee(s); 0 lease(s) failed.')
            ->assertSuccessful();
        $this->assertSame(InvoiceStatus::Open, $this->status($january));

        $this->travelTo(Carbon::parse('2027-01-02 00:15:00', 'Africa/Lagos'));
        $this->artisan('invoices:mark-overdue')
            ->expectsOutput('Marked 1 invoice(s) overdue; added 0 late fee(s); 0 lease(s) failed.')
            ->assertSuccessful();
        $this->assertSame(InvoiceStatus::Overdue, $this->status($january));

        $this->artisan('invoices:mark-overdue')
            ->expectsOutput('Marked 0 invoice(s) overdue; added 0 late fee(s); 0 lease(s) failed.')
            ->assertSuccessful();
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_paid_void_and_not_yet_due_invoices_are_left_alone(): void
    {
        $unpaid = $this->lease();
        $paid = $this->lease();
        $voided = $this->lease();
        app(RecordOfflinePayment::class)->handle($paid, Money::of(10_000_000, 'NGN'), CarbonImmutable::parse('2027-01-01'), null, null, $paid->tenant->landlord->owner);
        $voidInvoice = Invoice::query()->where('lease_id', $voided->id)->firstOrFail();
        app(VoidInvoice::class)->handle($voidInvoice, $voided->tenant->landlord->owner);
        $later = app(CreateOneOffCharge::class)->handle($unpaid, 'Repair', Money::of(5000, 'NGN'), CarbonImmutable::parse('2027-01-05'));

        $this->travelTo(Carbon::parse('2027-01-03 00:15:00', 'Africa/Lagos'));
        $this->artisan('invoices:mark-overdue')
            ->expectsOutput('Marked 1 invoice(s) overdue; added 0 late fee(s); 0 lease(s) failed.')
            ->assertSuccessful();

        $this->assertSame(InvoiceStatus::Overdue, Invoice::query()->where('lease_id', $unpaid->id)->where('kind', 'period')->firstOrFail()->status);
        $this->assertSame(InvoiceStatus::Paid, Invoice::query()->where('lease_id', $paid->id)->firstOrFail()->status);
        $this->assertSame(InvoiceStatus::Void, $this->status($voidInvoice));
        $this->assertSame(InvoiceStatus::Open, $this->status($later));
    }

    public function test_an_ended_lease_with_arrears_is_still_processed(): void
    {
        $lease = $this->lease([
            'starts_on' => '2026-11-01',
            'billing_starts_on' => '2026-11-01',
            'ends_on' => '2026-12-31',
            'status' => LeaseStatus::Ended,
        ]);
        // Simulate rows written before the overdue status existed.
        Invoice::query()->where('lease_id', $lease->id)->update(['status' => 'open']);

        $this->artisan('invoices:mark-overdue')
            ->expectsOutput('Marked 2 invoice(s) overdue; added 0 late fee(s); 0 lease(s) failed.')
            ->assertSuccessful();

        $this->assertSame(2, Invoice::query()->where('lease_id', $lease->id)->where('status', 'overdue')->count());
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_a_run_announces_every_overdue_invoice_of_the_lease(): void
    {
        Event::fake([OverdueInvoicesFound::class]);
        $lease = $this->lease(['starts_on' => '2026-12-01', 'billing_starts_on' => '2026-12-01', 'ends_on' => '2027-11-30']);
        [$december, $january] = Invoice::query()->orderBy('due_on')->get()->all();
        $this->assertSame(InvoiceStatus::Overdue, $december->status);

        $this->travelTo(Carbon::parse('2027-01-02 00:15:00', 'Africa/Lagos'));
        $result = app(ProcessOverdueInvoices::class)->handle($lease);

        $this->assertSame(['overdue' => 1, 'late_fees' => 0], $result);
        Event::assertDispatched(OverdueInvoicesFound::class, fn (OverdueInvoicesFound $event) => $event->leaseId === $lease->id
            && $event->invoiceIds === [$december->id, $january->id]
            && $event->today === '2027-01-02');
    }

    public function test_command_isolates_a_failing_lease_and_exits_with_failure(): void
    {
        Exceptions::fake();
        $first = $this->lease();
        $failing = $this->lease();
        $last = $this->lease();
        Invoice::updating(function (Invoice $invoice) use ($failing): void {
            if ($invoice->lease_id === $failing->id) {
                throw new RuntimeException('Overdue failed.');
            }
        });

        $this->travelTo(Carbon::parse('2027-01-02 00:15:00', 'Africa/Lagos'));
        $this->artisan('invoices:mark-overdue')
            ->expectsOutput("Lease {$failing->id}: Overdue failed.")
            ->expectsOutput('Marked 2 invoice(s) overdue; added 0 late fee(s); 1 lease(s) failed.')
            ->assertFailed();

        $this->assertSame('overdue', Invoice::query()->where('lease_id', $first->id)->value('status'));
        $this->assertSame('open', Invoice::query()->where('lease_id', $failing->id)->value('status'));
        $this->assertSame('overdue', Invoice::query()->where('lease_id', $last->id)->value('status'));
        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'Overdue failed.');
    }

    public function test_command_is_scheduled_after_invoice_generation_without_overlapping(): void
    {
        $events = collect(app(Schedule::class)->events());
        $overdue = $events->first(fn ($e) => str_contains((string) $e->command, 'invoices:mark-overdue'));
        $generate = $events->first(fn ($e) => str_contains((string) $e->command, 'invoices:generate'));

        $this->assertNotNull($overdue);
        $this->assertNotNull($generate);
        $this->assertSame('15 0 * * *', $overdue->expression);
        $this->assertSame('10 0 * * *', $generate->expression);
        $this->assertSame('Africa/Lagos', $overdue->timezone);
        $this->assertTrue($overdue->withoutOverlapping);
    }
}
```

Create `tests/Feature/Billing/LateFeeTest.php`:

```php
<?php

namespace Tests\Feature\Billing;

use App\Modules\Admin\Models\AuditLog;
use App\Modules\Billing\Accounting\LeaseAccounts;
use App\Modules\Billing\Actions\CreateOneOffCharge;
use App\Modules\Billing\Actions\GenerateInvoices;
use App\Modules\Billing\Actions\ProcessOverdueInvoices;
use App\Modules\Billing\Actions\VoidInvoice;
use App\Modules\Billing\Enums\InvoiceLineType;
use App\Modules\Billing\Enums\InvoiceStatus;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\InvoiceLine;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Payments\Actions\RecordOfflinePayment;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Actions\UpdateLateFee;
use App\Modules\Tenancy\Data\LateFeeSettings;
use App\Modules\Tenancy\Enums\LateFeeType;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\AssertsLedgerInvariants;
use Tests\Concerns\CreatesLandlords;
use Tests\TestCase;

class LateFeeTest extends TestCase
{
    use AssertsLedgerInvariants, CreatesLandlords, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-01 09:00:00', 'Africa/Lagos'));
    }

    /**
     * Monthly ₦100,000 lease from 2027-01-01 with $lateFee; January (due 2027-01-01) is invoiced.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function lease(LateFeeSettings $lateFee, array $attributes = []): Lease
    {
        $landlord = $this->createLandlord();
        $landlord->forceFill(['invoice_lead_days' => 0])->save();
        $unit = Unit::factory()->for(Property::factory()->for($landlord))->create();
        $lease = Lease::factory()->for($unit)->for(Tenant::factory()->for($landlord))->create($attributes + [
            'period' => LeasePeriod::Monthly,
            'rent' => Money::of(10_000_000, 'NGN'),
        ]);
        app(UpdateLateFee::class)->handle($lease, $lateFee);
        app(GenerateInvoices::class)->handle($lease);

        return $lease;
    }

    private function flat(int $graceDays = 3, bool $recurring = false): LateFeeSettings
    {
        return new LateFeeSettings(LateFeeType::Flat, 500_000, $graceDays, $recurring);
    }

    /**
     * @return array{overdue: int, late_fees: int}
     */
    private function runOn(string $date, Lease $lease): array
    {
        $this->travelTo(Carbon::parse("{$date} 00:15:00", 'Africa/Lagos'));

        return app(ProcessOverdueInvoices::class)->handle($lease);
    }

    private function pay(Lease $lease, int $amount, string $paidOn): void
    {
        app(RecordOfflinePayment::class)->handle($lease, Money::of($amount, 'NGN'), CarbonImmutable::parse($paidOn), null, null, $lease->tenant->landlord->owner);
    }

    private function january(Lease $lease): Invoice
    {
        return Invoice::query()->where('lease_id', $lease->id)->where('due_on', '2027-01-01')->where('kind', 'period')->firstOrFail();
    }

    /**
     * @return list<int>
     */
    private function fees(Lease $lease): array
    {
        return InvoiceLine::query()
            ->whereIn('invoice_id', Invoice::query()->where('lease_id', $lease->id)->select('id'))
            ->where('type', InvoiceLineType::LateFee->value)
            ->orderBy('late_fee_seq')
            ->toBase()
            ->pluck('amount')
            ->map(fn (mixed $amount) => (int) $amount)
            ->all();
    }

    public function test_no_fee_during_the_grace_days(): void
    {
        $lease = $this->lease($this->flat(graceDays: 3));

        $this->assertSame(['overdue' => 1, 'late_fees' => 0], $this->runOn('2027-01-04', $lease));
        $this->assertSame([], $this->fees($lease));
    }

    public function test_a_flat_fee_is_added_once_after_the_grace_days(): void
    {
        $lease = $this->lease($this->flat(graceDays: 3));

        $this->assertSame(['overdue' => 1, 'late_fees' => 1], $this->runOn('2027-01-05', $lease));

        $january = $this->january($lease)->load('lines');
        $fee = $january->lines->last();
        $this->assertSame(InvoiceLineType::LateFee, $fee?->type);
        $this->assertSame('Late fee', $fee->name);
        $this->assertSame(1, $fee->late_fee_seq);
        $this->assertSame(500_000, $fee->amount->amount);
        $this->assertSame(10_500_000, $january->total->amount);
        $this->assertSame(InvoiceStatus::Overdue, $january->status);
        $this->assertSame(10_500_000, app(LeaseAccounts::class)->receivableBalance($lease)->amount);
        $this->assertSame(2, Journal::query()->where('reference_type', 'invoice')->where('reference_id', $january->id)->count());
        $log = AuditLog::query()->where('action', 'invoice.late_fee_applied')->firstOrFail();
        $this->assertNull($log->actor_user_id);
        $this->assertSame(['total' => 10_000_000], $log->before);
        $this->assertSame(10_500_000, $log->after['total'] ?? null);
        $this->assertSame($lease->landlord_id, $log->landlord_id);

        $this->assertSame(0, $this->runOn('2027-01-05', $lease)['late_fees']);
        $this->assertSame(0, $this->runOn('2027-03-10', $lease)['late_fees']);
        $this->assertSame([500_000], $this->fees($lease));
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_a_recurring_fee_repeats_each_lease_period_and_catches_up_missed_days(): void
    {
        $lease = $this->lease($this->flat(graceDays: 3, recurring: true));

        // Job down since January: steps after Jan 4, Feb 4 and Mar 4 are all due on Mar 10.
        $this->assertSame(3, $this->runOn('2027-03-10', $lease)['late_fees']);
        $this->assertSame(['Late fee', 'Late fee 2', 'Late fee 3'], InvoiceLine::query()->where('type', 'late_fee')->orderBy('late_fee_seq')->pluck('name')->all());
        $this->assertSame(0, $this->runOn('2027-04-04', $lease)['late_fees']);
        $this->assertSame(1, $this->runOn('2027-04-05', $lease)['late_fees']);
        $this->assertSame([500_000, 500_000, 500_000, 500_000], $this->fees($lease));
        $this->assertSame(12_000_000, $this->january($lease)->total->amount);
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_a_percentage_fee_is_a_share_of_unpaid_rent_and_dues(): void
    {
        $lease = $this->lease(new LateFeeSettings(LateFeeType::Percent, 525, 0, false));
        $this->pay($lease, 4_000_000, '2027-01-01');

        $this->runOn('2027-01-02', $lease);

        // 5.25% of the ₦60,000 still unpaid.
        $this->assertSame([315_000], $this->fees($lease));
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_a_percentage_fee_is_at_least_one_kobo(): void
    {
        $lease = $this->lease(new LateFeeSettings(LateFeeType::Percent, 1, 0, false));
        $this->pay($lease, 9_999_900, '2027-01-01');

        $this->runOn('2027-01-02', $lease);

        $this->assertSame([1], $this->fees($lease));
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_fees_stop_when_the_invoice_is_paid_or_void(): void
    {
        $paid = $this->lease($this->flat(graceDays: 3, recurring: true));
        $this->runOn('2027-01-05', $paid);
        $this->pay($paid, 10_500_000, '2027-01-05');
        $this->assertSame(InvoiceStatus::Paid, $this->january($paid)->status);

        $voided = $this->lease($this->flat(graceDays: 3, recurring: true));
        app(VoidInvoice::class)->handle($this->january($voided), $voided->tenant->landlord->owner);

        $this->assertSame(0, $this->runOn('2027-03-10', $paid)['late_fees']);
        $this->assertSame(0, $this->runOn('2027-03-10', $voided)['late_fees']);
        $this->assertSame([500_000], $this->fees($paid));
        $this->assertSame([], $this->fees($voided));
        $this->assertLeaseLedgerMatchesInvoices($paid);
        $this->assertLeaseLedgerMatchesInvoices($voided);
    }

    public function test_one_off_charges_never_get_late_fees(): void
    {
        $lease = $this->lease($this->flat(graceDays: 0));
        $charge = app(CreateOneOffCharge::class)->handle($lease, 'Repair', Money::of(200_000, 'NGN'), CarbonImmutable::parse('2027-01-01'));

        $this->runOn('2027-01-10', $lease);

        $this->assertSame(InvoiceStatus::Overdue, $charge->fresh()?->status);
        $this->assertSame(0, InvoiceLine::query()->where('invoice_id', $charge->id)->where('type', 'late_fee')->count());
        $this->assertSame([500_000], $this->fees($lease));
    }

    public function test_an_ended_lease_keeps_accruing_on_its_arrears(): void
    {
        $lease = $this->lease($this->flat(graceDays: 3, recurring: true), ['ends_on' => '2027-01-31']);
        $this->travelTo(Carbon::parse('2027-02-02 00:05:00', 'Africa/Lagos'));
        $this->artisan('leases:sync-statuses')->assertSuccessful();
        $this->assertSame(LeaseStatus::Ended, $lease->fresh()?->status);

        $this->assertSame(3, $this->runOn('2027-03-10', $lease)['late_fees']);
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_settings_are_read_when_each_fee_is_applied(): void
    {
        $lease = $this->lease($this->flat(graceDays: 0, recurring: true));
        $this->runOn('2027-01-02', $lease);

        app(UpdateLateFee::class)->handle($lease, new LateFeeSettings(LateFeeType::Percent, 1_000, 0, true));
        $this->runOn('2027-02-02', $lease);

        app(UpdateLateFee::class)->handle($lease, LateFeeSettings::none());
        $this->runOn('2027-04-02', $lease);

        // Step 1 flat ₦5,000; step 2 is 10% of the unpaid ₦100,000 rent (late fees excluded); then off.
        $this->assertSame([500_000, 1_000_000], $this->fees($lease));
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_no_further_fees_once_only_late_fees_are_unpaid(): void
    {
        $lease = $this->lease($this->flat(graceDays: 0, recurring: true));
        $this->runOn('2027-01-02', $lease);
        $this->pay($lease, 10_000_000, '2027-01-02');

        // Still overdue (the fee is unpaid) and three steps are due by Mar 10, but rent is settled: no fee on a fee.
        $this->assertSame(0, $this->runOn('2027-03-10', $lease)['late_fees']);
        $this->assertSame([500_000], $this->fees($lease));
        $this->assertSame(InvoiceStatus::Overdue, $this->january($lease)->status);
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_payments_pay_rent_before_the_late_fee(): void
    {
        $lease = $this->lease($this->flat(graceDays: 0));
        $this->runOn('2027-01-02', $lease);

        $this->pay($lease, 10_000_000, '2027-01-02');

        $january = $this->january($lease)->load('lines');
        $this->assertSame(10_000_000, $january->lines[0]->paid_amount->amount);
        $this->assertTrue($january->lines[1]->paid_amount->isZero());
        $this->assertSame(InvoiceStatus::Overdue, $january->status);
        $this->assertSame(500_000, $january->outstanding()->amount);
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_the_command_adds_due_fees(): void
    {
        $lease = $this->lease($this->flat(graceDays: 3));
        $this->travelTo(Carbon::parse('2027-01-05 00:15:00', 'Africa/Lagos'));

        $this->artisan('invoices:mark-overdue')
            ->expectsOutput('Marked 1 invoice(s) overdue; added 1 late fee(s); 0 lease(s) failed.')
            ->assertSuccessful();

        $this->assertSame([500_000], $this->fees($lease));
    }

    public function test_the_database_allows_one_fee_per_step(): void
    {
        $lease = $this->lease($this->flat(graceDays: 0));
        $this->runOn('2027-01-02', $lease);
        $january = $this->january($lease);

        $this->expectException(QueryException::class);

        $line = new InvoiceLine;
        $line->forceFill([
            'invoice_id' => $january->id,
            'type' => InvoiceLineType::LateFee,
            'name' => 'Late fee',
            'amount' => Money::of(500_000, 'NGN'),
            'paid_amount' => Money::zero('NGN'),
            'late_fee_seq' => 1,
        ])->save();
    }
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test --env=testing tests/Feature/Billing/OverdueJobTest.php tests/Feature/Billing/LateFeeTest.php`
Expected: FAIL (command, classes and columns missing).

- [ ] **Step 3: Migration and line model**

Create `database/migrations/2026_12_09_000002_add_late_fee_columns_to_invoice_lines_table.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoice_lines', function (Blueprint $table) {
            // Step number of a late fee on its invoice (1 = first fee). Only late_fee lines have one.
            $table->smallInteger('late_fee_seq')->nullable();
            $table->timestamp('waived_at')->nullable();
            $table->foreignId('waived_by_user_id')->nullable()->constrained('users')->nullOnDelete();
        });

        // One fee per step, waived ones included, so a waived step is never applied again.
        DB::statement("CREATE UNIQUE INDEX invoice_lines_one_late_fee_per_step ON invoice_lines (invoice_id, late_fee_seq) WHERE type = 'late_fee'");
        DB::statement("ALTER TABLE invoice_lines ADD CONSTRAINT invoice_lines_late_fee_seq_check CHECK ((type = 'late_fee') = (late_fee_seq IS NOT NULL) AND (late_fee_seq IS NULL OR late_fee_seq >= 1))");
        // Only an unpaid late fee can be waived, and it stays unpaid (allocation skips waived lines).
        DB::statement("ALTER TABLE invoice_lines ADD CONSTRAINT invoice_lines_waiver_check CHECK (waived_at IS NULL OR (type = 'late_fee' AND paid_amount = 0))");
        // The daily overdue job looks for unpaid invoices past their due date.
        DB::statement("CREATE INDEX invoices_unpaid_due_on ON invoices (due_on) WHERE status IN ('open', 'partially_paid', 'overdue')");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS invoices_unpaid_due_on');
        DB::statement('ALTER TABLE invoice_lines DROP CONSTRAINT IF EXISTS invoice_lines_waiver_check');
        DB::statement('ALTER TABLE invoice_lines DROP CONSTRAINT IF EXISTS invoice_lines_late_fee_seq_check');
        DB::statement('DROP INDEX IF EXISTS invoice_lines_one_late_fee_per_step');

        Schema::table('invoice_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('waived_by_user_id');
            $table->dropColumn(['late_fee_seq', 'waived_at']);
        });
    }
};
```

Replace `app/Modules/Billing/Models/InvoiceLine.php`:

```php
<?php

namespace App\Modules\Billing\Models;

use App\Modules\Billing\Enums\InvoiceLineType;
use App\Support\Casts\MoneyCast;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $invoice_id
 * @property InvoiceLineType $type
 * @property string $name
 * @property Money $amount
 * @property Money $paid_amount
 * @property int|null $charge_template_id
 * @property int|null $late_fee_seq
 * @property Carbon|null $waived_at
 * @property int|null $waived_by_user_id
 * @property-read Invoice $invoice
 */
class InvoiceLine extends Model
{
    protected function casts(): array
    {
        return [
            'type' => InvoiceLineType::class,
            'amount' => MoneyCast::class.':amount,currency',
            'paid_amount' => MoneyCast::class.':paid_amount,currency',
            'charge_template_id' => 'integer',
            'late_fee_seq' => 'integer',
            'waived_at' => 'datetime',
            'waived_by_user_id' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Invoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function isWaived(): bool
    {
        return $this->waived_at !== null;
    }
}
```

- [ ] **Step 4: The late-fee rule and adding a fee**

Create `app/Modules/Billing/LateFees/LateFeeRule.php`:

```php
<?php

namespace App\Modules\Billing\LateFees;

use App\Modules\Billing\Enums\InvoiceKind;
use App\Modules\Billing\Enums\InvoiceLineType;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\InvoiceLine;
use App\Modules\Tenancy\Enums\LateFeeType;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * When late fees are due on an invoice and how much each one is (pending Margaret, decisions 3 and 4).
 */
final class LateFeeRule
{
    /** Defensive cap, same as LeaseSchedule (100 years of monthly periods). */
    public const MAX_STEPS = 1200;

    /**
     * Late-fee steps due on $invoice by $today. 0 for one-off invoices, leases without a late fee, or while
     * today <= due_on + grace days; 1 after that; with a recurring fee one more each time a further lease period
     * passes, counted from (due_on + grace days) with addMonthsNoOverflow (no drift).
     */
    public function stepsDue(Lease $lease, Invoice $invoice, CarbonImmutable $today): int
    {
        if ($invoice->kind !== InvoiceKind::Period || ! $lease->lateFee()->isOn()) {
            return 0;
        }

        $anchor = $invoice->due_on->addDays($lease->late_fee_grace_days);
        $day = $today->toDateString();

        if ($day <= $anchor->toDateString()) {
            return 0;
        }

        if (! $lease->late_fee_recurring) {
            return 1;
        }

        $months = $lease->period->months();
        $steps = 1;

        while ($steps < self::MAX_STEPS && $day > $anchor->addMonthsNoOverflow($steps * $months)->toDateString()) {
            $steps++;
        }

        return $steps;
    }

    /**
     * The next fee, or null when nothing applies. No fee of any type while only late fees are unpaid (rent and dues
     * settled), so fees never pile up on fees. Flat: the amount. Percent: bps of what is still unpaid on the
     * invoice's other lines (late fees excluded), rounded half up with a 1 kobo minimum.
     */
    public function amount(Lease $lease, Invoice $invoice): ?Money
    {
        $currency = $invoice->total->currency;
        $unpaid = (int) InvoiceLine::query()
            ->where('invoice_id', $invoice->id)
            ->where('type', '!=', InvoiceLineType::LateFee->value)
            ->sum(DB::raw('amount - paid_amount'));

        if ($unpaid <= 0) {
            return null;
        }

        return match ($lease->late_fee_type) {
            LateFeeType::None => null,
            LateFeeType::Flat => Money::of((int) $lease->late_fee_value, $currency),
            LateFeeType::Percent => $this->percentOf(Money::of($unpaid, $currency), (int) $lease->late_fee_value),
        };
    }

    private function percentOf(Money $unpaid, int $bps): Money
    {
        $fee = $unpaid->percentageBps($bps);

        return $fee->isZero() ? Money::of(1, $fee->currency) : $fee;
    }
}
```

Create `app/Modules/Billing/Actions/AddLateFee.php`:

```php
<?php

namespace App\Modules\Billing\Actions;

use App\Modules\Admin\Audit\AuditLogger;
use App\Modules\Billing\Accounting\LeaseAccounts;
use App\Modules\Billing\Enums\InvoiceLineType;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\InvoiceLine;
use App\Modules\Ledger\Posting\JournalLine;
use App\Modules\Ledger\Posting\PostJournal;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Money;
use Carbon\CarbonImmutable;

/**
 * Adds late-fee step $seq to an invoice: a late_fee line, a larger total, Dr receivable / Cr payable, and a
 * system audit row. The caller holds the lease and invoice locks (ProcessOverdueInvoices).
 */
final class AddLateFee
{
    public function __construct(
        private readonly PostJournal $post,
        private readonly LeaseAccounts $accounts,
        private readonly AuditLogger $audit,
    ) {}

    public function handle(Lease $lease, Invoice $invoice, int $seq, Money $amount, CarbonImmutable $today): InvoiceLine
    {
        $before = $invoice->total->amount;

        $line = new InvoiceLine;
        $line->forceFill([
            'invoice_id' => $invoice->id,
            'type' => InvoiceLineType::LateFee,
            'name' => $seq === 1 ? 'Late fee' : "Late fee {$seq}",
            'amount' => $amount,
            'paid_amount' => Money::zero($amount->currency),
            'late_fee_seq' => $seq,
        ])->save();

        $invoice->total = $invoice->total->add($amount);
        $invoice->refreshStatus($today);

        $this->post->handle("Invoice #{$invoice->id} late fee {$seq}", $lease->landlord_id, $invoice, [
            JournalLine::debit($this->accounts->receivable($lease), $amount),
            JournalLine::credit($this->accounts->payable($lease), $amount),
        ]);

        // The daily job applies fees, so there is no signed-in actor (actor_user_id stays null).
        $this->audit->record('invoice.late_fee_applied', $invoice, ['total' => $before], [
            'line_id' => $line->id,
            'late_fee_seq' => $seq,
            'amount' => $amount->amount,
            'total' => $invoice->total->amount,
            'currency' => $amount->currency,
        ], $lease->landlord_id);

        return $line;
    }
}
```

- [ ] **Step 5: The daily run, its event and command**

Create `app/Modules/Billing/Events/OverdueInvoicesFound.php`:

```php
<?php

namespace App\Modules\Billing\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched by the daily overdue run inside its transaction (lease row locked) with EVERY overdue invoice of the
 * lease, not only newly marked ones, so invoices issued already overdue are covered. Listeners must be idempotent.
 */
final class OverdueInvoicesFound
{
    use Dispatchable;

    /**
     * @param  list<int>  $invoiceIds
     * @param  string  $today  Y-m-d (Lagos) the run used
     */
    public function __construct(
        public readonly int $leaseId,
        public readonly array $invoiceIds,
        public readonly string $today,
    ) {}
}
```

Create `app/Modules/Billing/Actions/ProcessOverdueInvoices.php`:

```php
<?php

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Enums\InvoiceLineType;
use App\Modules\Billing\Enums\InvoiceStatus;
use App\Modules\Billing\Events\OverdueInvoicesFound;
use App\Modules\Billing\LateFees\LateFeeRule;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\InvoiceLine;
use App\Modules\Tenancy\Models\Lease;
use App\Support\BusinessDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class ProcessOverdueInvoices
{
    public function __construct(
        private readonly LateFeeRule $rule,
        private readonly AddLateFee $addLateFee,
    ) {}

    /**
     * Mark the lease's unpaid past-due invoices overdue and add the late fees that are due (pending Margaret,
     * decisions 1, 3, 4 and 5). Idempotent: locks the lease, then its invoices; fee steps already applied (waived
     * ones included) are skipped. An ended lease keeps accruing; paid and void invoices are never selected.
     *
     * @return array{overdue: int, late_fees: int} invoices newly marked overdue, fees added
     */
    public function handle(Lease $lease, ?CarbonImmutable $today = null): array
    {
        $today ??= BusinessDate::today();

        return DB::transaction(function () use ($lease, $today): array {
            $lease = Lease::query()->whereKey($lease->id)->lockForUpdate()->firstOrFail();

            $invoices = Invoice::query()
                ->where('lease_id', $lease->id)
                ->whereIn('status', InvoiceStatus::unpaidValues())
                ->where('due_on', '<', $today->toDateString())
                ->orderBy('due_on')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $marked = 0;
            $fees = 0;

            foreach ($invoices as $invoice) {
                if ($invoice->status !== InvoiceStatus::Overdue) {
                    $invoice->refreshStatus($today);
                    $marked += $invoice->status === InvoiceStatus::Overdue ? 1 : 0;
                }

                // A cancelled lease only has void invoices; the check keeps fees off it regardless.
                if ($invoice->status === InvoiceStatus::Overdue && ! $lease->isCancelled()) {
                    $fees += $this->applyLateFees($lease, $invoice, $today);
                }
            }

            $overdue = $invoices
                ->filter(fn (Invoice $invoice) => $invoice->status === InvoiceStatus::Overdue)
                ->map(fn (Invoice $invoice) => $invoice->id)
                ->values()
                ->all();

            if ($overdue !== []) {
                OverdueInvoicesFound::dispatch($lease->id, $overdue, $today->toDateString());
            }

            return ['overdue' => $marked, 'late_fees' => $fees];
        });
    }

    private function applyLateFees(Lease $lease, Invoice $invoice, CarbonImmutable $today): int
    {
        $due = $this->rule->stepsDue($lease, $invoice, $today);
        $applied = (int) InvoiceLine::query()
            ->where('invoice_id', $invoice->id)
            ->where('type', InvoiceLineType::LateFee->value)
            ->max('late_fee_seq');
        $added = 0;

        for ($seq = $applied + 1; $seq <= $due; $seq++) {
            $amount = $this->rule->amount($lease, $invoice);

            if ($amount === null) {
                break;
            }

            $this->addLateFee->handle($lease, $invoice, $seq, $amount, $today);
            $added++;
        }

        return $added;
    }
}
```

Create `app/Modules/Billing/Console/MarkOverdueInvoicesCommand.php`:

```php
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
```

In `app/Modules/Billing/BillingServiceProvider.php` add `use App\Modules\Billing\Console\MarkOverdueInvoicesCommand;` and replace `$this->commands([GenerateInvoicesCommand::class]);` with:

```php
            $this->commands([GenerateInvoicesCommand::class, MarkOverdueInvoicesCommand::class]);
```

In `routes/console.php` append:

```php
// After invoices:generate so tonight's invoices are checked too. Locks each lease row first (same order as
// generation and allocation), so a manual run alongside the schedule is safe.
Schedule::command('invoices:mark-overdue')
    ->dailyAt('00:15')
    ->timezone((string) config('ibudo.timezone'))
    ->withoutOverlapping();
```

- [ ] **Step 6: Run tests to verify they pass**

Run: `php artisan migrate --env=testing && php artisan test --env=testing tests/Feature/Billing tests/Feature/Payments`
Expected: PASS.

- [ ] **Step 7: Lint, analyse, commit**

```bash
vendor/bin/pint --dirty
vendor/bin/phpstan analyse --memory-limit=1G
git add database/migrations/2026_12_09_000002_add_late_fee_columns_to_invoice_lines_table.php app/Modules/Billing routes/console.php tests/Feature/Billing/OverdueJobTest.php tests/Feature/Billing/LateFeeTest.php
git commit -m "feat(billing): daily overdue job with per-lease late fees"
```

---

### Task 4: Waive a late fee

**Files:**
- Create: `app/Modules/Billing/Actions/WaiveLateFee.php`, `app/Modules/Billing/Exceptions/LateFeeNotWaivableException.php`, `app/Modules/Billing/Http/Controllers/LateFeeController.php`, `tests/Feature/Billing/WaiveLateFeeTest.php`
- Modify: `app/Modules/Billing/Policies/InvoicePolicy.php`, `app/Modules/Billing/routes.php`, `app/Modules/Payments/Allocation/AllocateLeasePayments.php`
- Test: `tests/Feature/Billing/WaiveLateFeeTest.php`, `tests/Feature/Billing tests/Feature/Payments`

**Interfaces:**
- Consumes: `ProcessOverdueInvoices`, `UpdateLateFee` (tests), `Invoice::refreshStatus()`, `LeaseCharges`, `LeaseAccounts`, `PostJournal`, `AuditLogger`.
- Produces:
  - `WaiveLateFee::handle(InvoiceLine, User $by): InvoiceLine` (mirror journal `Invoice #{id} late fee {n} waived`, `waived_at`, `waived_by_user_id`, total reduced, status recomputed)
  - `LateFeeNotWaivableException` messages: `Only late fees can be waived.`, `This late fee is already waived.`, `This invoice is void.`, `Payments are applied to this late fee. Reverse a payment first.`
  - `InvoicePolicy::waiveLateFee(User, Invoice)` (same rule as void: `tenants.view` + `charges.manage`, in scope)
  - Route `POST invoice-lines/{invoiceLine}/waive` -> `invoice-lines.waive`; error key `invoice`; audit `invoice.late_fee_waived`
  - Allocation skips waived lines.

- [ ] **Step 1: Write the failing tests**

Create `tests/Feature/Billing/WaiveLateFeeTest.php`:

```php
<?php

namespace Tests\Feature\Billing;

use App\Models\User;
use App\Modules\Admin\Models\AuditLog;
use App\Modules\Billing\Accounting\LeaseAccounts;
use App\Modules\Billing\Actions\GenerateInvoices;
use App\Modules\Billing\Actions\ProcessOverdueInvoices;
use App\Modules\Billing\Enums\InvoiceStatus;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\InvoiceLine;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Payments\Actions\RecordOfflinePayment;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\ManagerScope;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Actions\UpdateLateFee;
use App\Modules\Tenancy\Data\LateFeeSettings;
use App\Modules\Tenancy\Enums\LateFeeType;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\AssertsLedgerInvariants;
use Tests\Concerns\CreatesLandlords;
use Tests\Concerns\CreatesManagers;
use Tests\TestCase;

class WaiveLateFeeTest extends TestCase
{
    use AssertsLedgerInvariants, CreatesLandlords, CreatesManagers, RefreshDatabase;

    private Lease $lease;

    private Property $property;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-01 09:00:00', 'Africa/Lagos'));
        $landlord = $this->createLandlord();
        $landlord->forceFill(['invoice_lead_days' => 0])->save();
        $this->property = Property::factory()->for($landlord)->create();
        $this->lease = Lease::factory()->for(Unit::factory()->for($this->property))->for(Tenant::factory()->for($landlord))->create([
            'period' => LeasePeriod::Monthly,
            'rent' => Money::of(10_000_000, 'NGN'),
        ]);
        app(UpdateLateFee::class)->handle($this->lease, new LateFeeSettings(LateFeeType::Flat, 500_000, 0, true));
        app(GenerateInvoices::class)->handle($this->lease);

        // Jan 2: the January invoice is overdue and gets its ₦5,000 late fee (repeating each period while unpaid).
        $this->travelTo(Carbon::parse('2027-01-02 10:00:00', 'Africa/Lagos'));
        app(ProcessOverdueInvoices::class)->handle($this->lease);
    }

    private function owner(): User
    {
        return $this->lease->tenant->landlord->owner;
    }

    private function fee(): InvoiceLine
    {
        return InvoiceLine::query()->where('type', 'late_fee')->firstOrFail();
    }

    private function invoice(): Invoice
    {
        return Invoice::query()->firstOrFail();
    }

    private function pay(int $amount): void
    {
        app(RecordOfflinePayment::class)->handle($this->lease, Money::of($amount, 'NGN'), CarbonImmutable::parse('2027-01-02'), null, null, $this->owner());
    }

    public function test_owner_waives_an_unpaid_late_fee(): void
    {
        $fee = $this->fee();

        $this->actingAs($this->owner())->post(route('invoice-lines.waive', $fee))->assertSessionHasNoErrors();

        $fee->refresh();
        $this->assertNotNull($fee->waived_at);
        $this->assertSame($this->owner()->id, $fee->waived_by_user_id);
        $invoice = $this->invoice();
        $this->assertSame(10_000_000, $invoice->total->amount);
        $this->assertSame(InvoiceStatus::Overdue, $invoice->status);
        $this->assertSame(10_000_000, app(LeaseAccounts::class)->receivableBalance($this->lease)->amount);
        $this->assertSame(3, Journal::query()->where('reference_type', 'invoice')->where('reference_id', $invoice->id)->count());
        $log = AuditLog::query()->where('action', 'invoice.late_fee_waived')->firstOrFail();
        $this->assertSame(['total' => 10_500_000], $log->before);
        $this->assertSame(10_000_000, $log->after['total'] ?? null);
        $this->assertSame(500_000, $log->after['amount'] ?? null);
        $this->assertSame($this->owner()->id, $log->actor_user_id);
        $this->assertLeaseLedgerMatchesInvoices($this->lease);
    }

    public function test_a_waived_step_is_never_applied_again(): void
    {
        $this->actingAs($this->owner())->post(route('invoice-lines.waive', $this->fee()));

        app(ProcessOverdueInvoices::class)->handle($this->lease);
        $this->travelTo(Carbon::parse('2027-03-10 00:15:00', 'Africa/Lagos'));
        app(ProcessOverdueInvoices::class)->handle($this->lease);

        // Recurring: steps after Jan 1, Feb 1 and Mar 1 are due; step 1 stays waived, steps 2 and 3 are added.
        $fees = InvoiceLine::query()->where('type', 'late_fee')->orderBy('late_fee_seq')->get();
        $this->assertSame([1, 2, 3], $fees->pluck('late_fee_seq')->all());
        $this->assertSame([true, false, false], $fees->map(fn (InvoiceLine $line) => $line->isWaived())->all());
        $this->assertSame(11_000_000, $this->invoice()->total->amount);
        $this->assertLeaseLedgerMatchesInvoices($this->lease);
    }

    public function test_waiving_the_last_unpaid_amount_settles_the_invoice(): void
    {
        $this->pay(10_000_000);
        $this->assertSame(InvoiceStatus::Overdue, $this->invoice()->status);

        $this->actingAs($this->owner())->post(route('invoice-lines.waive', $this->fee()))->assertSessionHasNoErrors();

        $this->assertSame(InvoiceStatus::Paid, $this->invoice()->status);
        $this->assertTrue(app(LeaseAccounts::class)->receivableBalance($this->lease)->isZero());
        $this->assertLeaseLedgerMatchesInvoices($this->lease);
    }

    public function test_a_paid_late_fee_cannot_be_waived(): void
    {
        $this->pay(10_500_000);

        $this->actingAs($this->owner())->post(route('invoice-lines.waive', $this->fee()))
            ->assertSessionHasErrors(['invoice' => 'Payments are applied to this late fee. Reverse a payment first.']);

        $this->assertNull($this->fee()->waived_at);
        $this->assertSame(10_500_000, $this->invoice()->total->amount);
        $this->assertSame(0, AuditLog::query()->where('action', 'invoice.late_fee_waived')->count());
    }

    public function test_only_unwaived_late_fees_can_be_waived(): void
    {
        $rent = InvoiceLine::query()->where('type', 'rent')->firstOrFail();

        $this->actingAs($this->owner())->post(route('invoice-lines.waive', $rent))
            ->assertSessionHasErrors(['invoice' => 'Only late fees can be waived.']);
        $this->actingAs($this->owner())->post(route('invoice-lines.waive', $this->fee()))->assertSessionHasNoErrors();
        $this->actingAs($this->owner())->post(route('invoice-lines.waive', $this->fee()))
            ->assertSessionHasErrors(['invoice' => 'This late fee is already waived.']);

        $this->assertSame(10_000_000, $this->invoice()->total->amount);
        $this->assertLeaseLedgerMatchesInvoices($this->lease);
    }

    public function test_managers_need_charges_manage_in_scope(): void
    {
        $landlord = $this->lease->tenant->landlord;
        $other = Property::factory()->for($landlord)->create();
        $viewer = $this->createManager($landlord, ManagerScope::All, [LandlordPermission::TenantsView, LandlordPermission::PaymentsView])->manager;
        $elsewhere = $this->createManager($landlord, ManagerScope::Selected, [LandlordPermission::TenantsView, LandlordPermission::ChargesManage], [$other])->manager;
        $charges = $this->createManager($landlord, ManagerScope::Selected, [LandlordPermission::TenantsView, LandlordPermission::ChargesManage], [$this->property])->manager;

        $this->actingAs($viewer)->post(route('invoice-lines.waive', $this->fee()))->assertForbidden();
        $this->actingAs($elsewhere)->post(route('invoice-lines.waive', $this->fee()))->assertForbidden();
        $this->actingAs($this->createLandlord()->owner)->post(route('invoice-lines.waive', $this->fee()))->assertForbidden();
        $this->assertNull($this->fee()->waived_at);

        $this->actingAs($charges)->post(route('invoice-lines.waive', $this->fee()))->assertSessionHasNoErrors();
        $this->assertSame($charges->id, AuditLog::query()->where('action', 'invoice.late_fee_waived')->firstOrFail()->actor_user_id);
    }

    public function test_allocation_skips_waived_lines(): void
    {
        $this->actingAs($this->owner())->post(route('invoice-lines.waive', $this->fee()));

        $this->pay(10_000_000);

        $this->assertTrue($this->fee()->paid_amount->isZero());
        $this->assertSame(InvoiceStatus::Paid, $this->invoice()->status);
        $this->assertLeaseLedgerMatchesInvoices($this->lease);
    }
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test --env=testing tests/Feature/Billing/WaiveLateFeeTest.php`
Expected: FAIL (route `invoice-lines.waive` not defined).

- [ ] **Step 3: Implement**

Create `app/Modules/Billing/Exceptions/LateFeeNotWaivableException.php`:

```php
<?php

namespace App\Modules\Billing\Exceptions;

use RuntimeException;

final class LateFeeNotWaivableException extends RuntimeException {}
```

Create `app/Modules/Billing/Actions/WaiveLateFee.php`:

```php
<?php

namespace App\Modules\Billing\Actions;

use App\Models\User;
use App\Modules\Billing\Accounting\LeaseAccounts;
use App\Modules\Billing\Enums\InvoiceLineType;
use App\Modules\Billing\Enums\InvoiceStatus;
use App\Modules\Billing\Exceptions\LateFeeNotWaivableException;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\InvoiceLine;
use App\Modules\Ledger\Posting\JournalLine;
use App\Modules\Ledger\Posting\PostJournal;
use App\Modules\Tenancy\Models\Lease;
use Illuminate\Support\Facades\DB;

/**
 * Write off one unpaid late fee (pending Margaret, decision 6): mirror journal, line marked waived, invoice total
 * reduced. The line row stays, so its step is never applied again. Lock order: lease, invoice, line.
 */
final class WaiveLateFee
{
    public function __construct(
        private readonly PostJournal $post,
        private readonly LeaseAccounts $accounts,
    ) {}

    public function handle(InvoiceLine $line, User $by): InvoiceLine
    {
        return DB::transaction(function () use ($line, $by): InvoiceLine {
            $leaseId = (int) Invoice::query()->whereKey($line->invoice_id)->value('lease_id');
            $lease = Lease::query()->whereKey($leaseId)->lockForUpdate()->firstOrFail();
            $invoice = Invoice::query()->whereKey($line->invoice_id)->lockForUpdate()->firstOrFail();
            $line = InvoiceLine::query()->whereKey($line->id)->lockForUpdate()->firstOrFail();

            if ($line->type !== InvoiceLineType::LateFee) {
                throw new LateFeeNotWaivableException('Only late fees can be waived.');
            }

            if ($line->isWaived()) {
                throw new LateFeeNotWaivableException('This late fee is already waived.');
            }

            if ($invoice->status === InvoiceStatus::Void) {
                throw new LateFeeNotWaivableException('This invoice is void.');
            }

            // Allocation pays rent and dues first, so an unpaid fee line also guarantees paid_amount <= new total.
            if (! $line->paid_amount->isZero()) {
                throw new LateFeeNotWaivableException('Payments are applied to this late fee. Reverse a payment first.');
            }

            $this->post->handle("Invoice #{$invoice->id} late fee {$line->late_fee_seq} waived", $lease->landlord_id, $invoice, [
                JournalLine::debit($this->accounts->payable($lease), $line->amount),
                JournalLine::credit($this->accounts->receivable($lease), $line->amount),
            ]);

            $line->forceFill(['waived_at' => now(), 'waived_by_user_id' => $by->id])->save();

            $invoice->total = $invoice->total->subtract($line->amount);
            $invoice->refreshStatus();

            return $line->setRelation('invoice', $invoice);
        });
    }
}
```

In `app/Modules/Billing/Policies/InvoicePolicy.php` add:

```php
    /**
     * Waiving a late fee writes money off, like voiding (pending Margaret, decision 6).
     */
    public function waiveLateFee(User $user, Invoice $invoice): bool
    {
        return $this->charges->allowed($user, $invoice->lease);
    }
```

Create `app/Modules/Billing/Http/Controllers/LateFeeController.php`:

```php
<?php

namespace App\Modules\Billing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Admin\Audit\AuditLogger;
use App\Modules\Billing\Actions\WaiveLateFee;
use App\Modules\Billing\Exceptions\LateFeeNotWaivableException;
use App\Modules\Billing\Models\InvoiceLine;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * Late-fee write-offs. Audited for owners and managers alike (money write).
 */
class LateFeeController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function waive(Request $request, InvoiceLine $invoiceLine, WaiveLateFee $waiveLateFee): RedirectResponse
    {
        Gate::authorize('waiveLateFee', $invoiceLine->invoice);

        /** @var User $user */
        $user = $request->user();

        try {
            $line = $waiveLateFee->handle($invoiceLine, $user);
        } catch (LateFeeNotWaivableException $e) {
            return back()->withErrors(['invoice' => $e->getMessage()]);
        }

        // From the values the action saw under the lock: the waive subtracts exactly the line amount.
        $invoice = $line->invoice;
        $before = ['total' => $invoice->total->amount + $line->amount->amount];

        $this->audit->record('invoice.late_fee_waived', $invoice, $before, [
            'line_id' => $line->id,
            'late_fee_seq' => $line->late_fee_seq,
            'amount' => $line->amount->amount,
            'total' => $invoice->total->amount,
            'currency' => $line->amount->currency,
        ], $invoice->landlord_id);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Late fee waived.']);

        return back();
    }
}
```

In `app/Modules/Billing/routes.php` add `use App\Modules\Billing\Http\Controllers\LateFeeController;` and append:

```php
Route::post('invoice-lines/{invoiceLine}/waive', [LateFeeController::class, 'waive'])
    ->whereNumber('invoiceLine')
    ->name('invoice-lines.waive');
```

In `app/Modules/Payments/Allocation/AllocateLeasePayments.php`, after `->whereColumn('invoice_lines.paid_amount', '<', 'invoice_lines.amount')` add:

```php
                ->whereNull('invoice_lines.waived_at')
```

- [ ] **Step 4: Run tests to verify they pass**

Run: `php artisan test --env=testing tests/Feature/Billing tests/Feature/Payments`
Expected: PASS.

- [ ] **Step 5: Lint, analyse, commit**

```bash
vendor/bin/pint --dirty
vendor/bin/phpstan analyse --memory-limit=1G
git add app/Modules/Billing app/Modules/Payments/Allocation/AllocateLeasePayments.php tests/Feature/Billing/WaiveLateFeeTest.php
git commit -m "feat(billing): waive an unpaid late fee with a mirror journal"
```

---

### Task 5: Tenant payment events

**Files:**
- Create: `database/migrations/2026_12_09_000003_create_tenant_payment_events_table.php`, `app/Modules/Payments/Enums/PaymentEventKind.php`, `app/Modules/Payments/Models/TenantPaymentEvent.php`, `app/Modules/Payments/History/PaymentHistory.php`, `app/Modules/Payments/Listeners/RecordOverdueEvents.php`, `tests/Feature/Payments/PaymentEventsTest.php`
- Modify: `app/Modules/Payments/Allocation/AllocateLeasePayments.php` (full replacement), `app/Modules/Payments/Actions/ReversePayment.php`, `app/Modules/Payments/PaymentsServiceProvider.php`
- Test: `tests/Feature/Payments/PaymentEventsTest.php`, `tests/Feature/Billing tests/Feature/Payments`

**Interfaces:**
- Consumes: `OverdueInvoicesFound` and `ProcessOverdueInvoices` (Task 3), `InvoiceStatus` (Task 1), `Invoice::syncPaid()`, `Invoice::outstanding()`.
- Produces:
  - Table `tenant_payment_events` (id, landlord_id, tenant_id, lease_id, invoice_id, payment_id nullable, kind, days_late, amount, currency, occurred_on, reversed_at nullable, timestamps); append-only trigger `tenant_payment_events_guard()`; unique index `tenant_payment_events_one_overdue_per_invoice`.
  - `PaymentEventKind::{OnTime,Late,Partial,Overdue}` (`on_time`, `late`, `partial`, `overdue`), `label()`.
  - `TenantPaymentEvent` model (kind enum, `amount` Money, `occurred_on` date, `reversed_at`; relations `lease`, `invoice`).
  - `PaymentHistory::recordAllocation(Invoice, list<array{payment_id: int, paid_on: string, amount: int}> $shares)` (an on_time completion also sets `reversed_at` on the invoice's live overdue event), `recordOverdue(Invoice, CarbonImmutable $today)`, `reverse(Payment)`.
  - `AllocateLeasePayments` constructor takes `PaymentHistory`; `ReversePayment` constructor takes `PaymentHistory`.
  - Listener `RecordOverdueEvents` on `OverdueInvoicesFound`.

- [ ] **Step 1: Write the failing tests**

Create `tests/Feature/Payments/PaymentEventsTest.php`:

```php
<?php

namespace Tests\Feature\Payments;

use App\Modules\Billing\Actions\GenerateInvoices;
use App\Modules\Billing\Actions\ProcessOverdueInvoices;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Payments\Actions\RecordOfflinePayment;
use App\Modules\Payments\Actions\ReversePayment;
use App\Modules\Payments\Enums\PaymentEventKind;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\TenantPaymentEvent;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\Concerns\AssertsLedgerInvariants;
use Tests\Concerns\CreatesLandlords;
use Tests\TestCase;

class PaymentEventsTest extends TestCase
{
    use AssertsLedgerInvariants, CreatesLandlords, RefreshDatabase;

    private Lease $lease;

    private Invoice $january;

    private Invoice $february;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-15 10:00:00', 'Africa/Lagos'));
        $landlord = $this->createLandlord();
        $landlord->forceFill(['invoice_lead_days' => 30])->save();
        $this->lease = Lease::factory()
            ->for(Unit::factory()->for(Property::factory()->for($landlord)))
            ->for(Tenant::factory()->for($landlord))
            ->create(['period' => LeasePeriod::Monthly, 'rent' => Money::of(10_000_000, 'NGN')]);
        app(GenerateInvoices::class)->handle($this->lease);
        [$this->january, $this->february] = Invoice::query()->orderBy('due_on')->get()->all();
    }

    private function pay(int $amount, string $paidOn): Payment
    {
        return app(RecordOfflinePayment::class)->handle($this->lease, Money::of($amount, 'NGN'), CarbonImmutable::parse($paidOn), null, null, $this->lease->tenant->landlord->owner);
    }

    /**
     * @return list<array{string, int, int, int|null}> kind, invoice id, amount, days late
     */
    private function events(): array
    {
        return TenantPaymentEvent::query()
            ->whereNull('reversed_at')
            ->orderBy('id')
            ->get()
            ->map(fn (TenantPaymentEvent $event) => [$event->kind->value, $event->invoice_id, $event->amount->amount, $event->days_late])
            ->all();
    }

    public function test_a_payment_after_the_due_date_that_settles_the_invoice_is_late(): void
    {
        $payment = $this->pay(10_000_000, '2027-01-10');

        $this->assertSame([['late', $this->january->id, 10_000_000, 9]], $this->events());
        $event = TenantPaymentEvent::query()->firstOrFail();
        $this->assertSame($payment->id, $event->payment_id);
        $this->assertSame($this->lease->tenant_id, $event->tenant_id);
        $this->assertSame($this->lease->landlord_id, $event->landlord_id);
        $this->assertSame('2027-01-10', $event->occurred_on->toDateString());
        $this->assertLeaseLedgerMatchesInvoices($this->lease);
    }

    public function test_a_payment_on_or_before_the_due_date_is_on_time(): void
    {
        $this->pay(20_000_000, '2027-01-15');

        $this->assertSame([
            ['late', $this->january->id, 10_000_000, 14],
            ['on_time', $this->february->id, 10_000_000, 0],
        ], $this->events());
    }

    public function test_a_share_that_leaves_the_invoice_unpaid_is_partial(): void
    {
        $this->pay(4_000_000, '2027-01-05');
        $this->pay(6_000_000, '2027-01-12');

        $this->assertSame([
            ['partial', $this->january->id, 4_000_000, 4],
            ['late', $this->january->id, 6_000_000, 11],
        ], $this->events());
        $this->assertLeaseLedgerMatchesInvoices($this->lease);
    }

    public function test_the_overdue_job_records_one_overdue_event_per_invoice(): void
    {
        $this->pay(4_000_000, '2027-01-05');

        app(ProcessOverdueInvoices::class)->handle($this->lease);
        app(ProcessOverdueInvoices::class)->handle($this->lease);

        $overdue = TenantPaymentEvent::query()->where('kind', PaymentEventKind::Overdue->value)->get();
        $this->assertCount(1, $overdue);
        $this->assertSame($this->january->id, $overdue[0]->invoice_id);
        $this->assertNull($overdue[0]->payment_id);
        $this->assertSame(6_000_000, $overdue[0]->amount->amount);
        $this->assertSame(14, $overdue[0]->days_late);
        $this->assertSame('2027-01-15', $overdue[0]->occurred_on->toDateString());
    }

    public function test_reversing_a_payment_marks_its_events_and_records_overdue(): void
    {
        $payment = $this->pay(10_000_000, '2027-01-10');

        app(ReversePayment::class)->handle($payment, 'Bounced', $this->lease->tenant->landlord->owner);
        app(ProcessOverdueInvoices::class)->handle($this->lease);

        $this->assertNotNull(TenantPaymentEvent::query()->where('payment_id', $payment->id)->firstOrFail()->reversed_at);
        $this->assertSame([['overdue', $this->january->id, 10_000_000, 14]], $this->events());
        $this->assertSame(1, TenantPaymentEvent::query()->where('kind', 'overdue')->count());
        $this->assertLeaseLedgerMatchesInvoices($this->lease);
    }

    public function test_an_on_time_payment_recorded_late_clears_the_overdue_event(): void
    {
        app(ProcessOverdueInvoices::class)->handle($this->lease);
        $this->assertSame([['overdue', $this->january->id, 10_000_000, 14]], $this->events());

        // The tenant paid on Jan 1; the landlord records it on Jan 15.
        $this->pay(10_000_000, '2027-01-01');

        $this->assertSame([['on_time', $this->january->id, 10_000_000, 0]], $this->events());
        $this->assertNotNull(TenantPaymentEvent::query()->where('kind', 'overdue')->firstOrFail()->reversed_at);
        $this->assertLeaseLedgerMatchesInvoices($this->lease);
    }

    public function test_events_are_append_only(): void
    {
        $this->pay(10_000_000, '2027-01-10');
        $event = TenantPaymentEvent::query()->firstOrFail();

        foreach ([
            fn () => DB::table('tenant_payment_events')->where('id', $event->id)->update(['amount' => 1]),
            fn () => DB::table('tenant_payment_events')->where('id', $event->id)->delete(),
        ] as $write) {
            try {
                DB::transaction($write);
                $this->fail('The database accepted a change to a payment event.');
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(LogicException::class);
        $event->delete();
    }
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test --env=testing tests/Feature/Payments/PaymentEventsTest.php`
Expected: FAIL (table and classes missing).

- [ ] **Step 3: Migration, enum, model**

Create `database/migrations/2026_12_09_000003_create_tenant_payment_events_table.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_payment_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('landlord_id')->constrained()->restrictOnDelete();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('lease_id')->constrained()->restrictOnDelete();
            $table->foreignId('invoice_id')->constrained()->restrictOnDelete();
            $table->foreignId('payment_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('kind', 10);
            $table->integer('days_late');
            $table->bigInteger('amount');
            $table->char('currency', 3);
            $table->date('occurred_on');
            $table->timestamp('reversed_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'occurred_on']);
            $table->index('lease_id');
            $table->index('payment_id');
        });

        DB::statement("ALTER TABLE tenant_payment_events ADD CONSTRAINT tenant_payment_events_kind_check CHECK (kind IN ('on_time', 'late', 'partial', 'overdue'))");
        DB::statement("ALTER TABLE tenant_payment_events ADD CONSTRAINT tenant_payment_events_payment_check CHECK ((kind = 'overdue') = (payment_id IS NULL))");
        DB::statement('ALTER TABLE tenant_payment_events ADD CONSTRAINT tenant_payment_events_amount_positive CHECK (amount > 0)');
        DB::statement('ALTER TABLE tenant_payment_events ADD CONSTRAINT tenant_payment_events_days_late_check CHECK (days_late >= 0)');
        // One live overdue event per invoice (pending Margaret, decision 7).
        DB::statement("CREATE UNIQUE INDEX tenant_payment_events_one_overdue_per_invoice ON tenant_payment_events (invoice_id) WHERE kind = 'overdue' AND reversed_at IS NULL");

        // Append-only: no deletes; an update may only set reversed_at once (and touch updated_at).
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION tenant_payment_events_guard() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'tenant_payment_events is append-only';
                END IF;
                IF OLD.reversed_at IS NOT NULL
                    OR (to_jsonb(NEW) - 'reversed_at' - 'updated_at') IS DISTINCT FROM (to_jsonb(OLD) - 'reversed_at' - 'updated_at') THEN
                    RAISE EXCEPTION 'tenant_payment_events rows only change by setting reversed_at once';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER tenant_payment_events_append_only BEFORE UPDATE OR DELETE ON tenant_payment_events
                FOR EACH ROW EXECUTE FUNCTION tenant_payment_events_guard();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_payment_events');
        DB::unprepared('DROP FUNCTION IF EXISTS tenant_payment_events_guard()');
    }
};
```

Create `app/Modules/Payments/Enums/PaymentEventKind.php`:

```php
<?php

namespace App\Modules\Payments\Enums;

enum PaymentEventKind: string
{
    case OnTime = 'on_time';
    case Late = 'late';
    case Partial = 'partial';
    case Overdue = 'overdue';

    public function label(): string
    {
        return match ($this) {
            self::OnTime => 'Paid on time',
            self::Late => 'Paid late',
            self::Partial => 'Part payment',
            self::Overdue => 'Overdue',
        };
    }
}
```

Create `app/Modules/Payments/Models/TenantPaymentEvent.php`:

```php
<?php

namespace App\Modules\Payments\Models;

use App\Modules\Billing\Models\Invoice;
use App\Modules\Payments\Enums\PaymentEventKind;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Casts\MoneyCast;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One payment outcome in a tenant's history. Append-only: only reversed_at may be set, once (Postgres trigger
 * tenant_payment_events_guard plus these model guards). Written only by PaymentHistory.
 *
 * @property int $id
 * @property int $landlord_id
 * @property int $tenant_id
 * @property int $lease_id
 * @property int $invoice_id
 * @property int|null $payment_id
 * @property PaymentEventKind $kind
 * @property int $days_late
 * @property Money $amount
 * @property CarbonImmutable $occurred_on
 * @property Carbon|null $reversed_at
 * @property-read Lease $lease
 * @property-read Invoice $invoice
 */
class TenantPaymentEvent extends Model
{
    protected function casts(): array
    {
        return [
            'kind' => PaymentEventKind::class,
            'days_late' => 'integer',
            'amount' => MoneyCast::class.':amount,currency',
            'occurred_on' => 'immutable_date',
            'reversed_at' => 'datetime',
            'payment_id' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $event): void {
            $changed = array_diff(array_keys($event->getDirty()), ['reversed_at', 'updated_at']);

            if ($changed !== [] || $event->getOriginal('reversed_at') !== null) {
                throw new LogicException('Payment events are append-only.');
            }
        });
        static::deleting(fn () => throw new LogicException('Payment events are append-only.'));
    }

    /**
     * @return BelongsTo<Lease, $this>
     */
    public function lease(): BelongsTo
    {
        return $this->belongsTo(Lease::class);
    }

    /**
     * @return BelongsTo<Invoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
```

- [ ] **Step 4: The history writer and its listener**

Create `app/Modules/Payments/History/PaymentHistory.php`:

```php
<?php

namespace App\Modules\Payments\History;

use App\Modules\Billing\Enums\InvoiceStatus;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Payments\Enums\PaymentEventKind;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\TenantPaymentEvent;
use App\Support\Money;
use Carbon\CarbonImmutable;

/**
 * The only writer of tenant_payment_events (pending Margaret, decision 7). Callers hold the lease lock.
 */
final class PaymentHistory
{
    /**
     * Money from payments reached an invoice in one allocation run. The share that completes the invoice records
     * on_time (paid_on <= due_on) or late (days_late = paid_on - due_on); every other share records partial. An
     * on_time completion sets reversed_at on the invoice's live overdue event (it was never really overdue).
     *
     * @param  list<array{payment_id: int, paid_on: string, amount: int}>  $shares  in allocation order
     */
    public function recordAllocation(Invoice $invoice, array $shares): void
    {
        $settled = $invoice->status === InvoiceStatus::Paid;
        $last = count($shares) - 1;

        foreach ($shares as $i => $share) {
            $daysLate = max(0, self::daysBetween($invoice->due_on->toDateString(), $share['paid_on']));
            $kind = match (true) {
                ! $settled || $i !== $last => PaymentEventKind::Partial,
                $daysLate === 0 => PaymentEventKind::OnTime,
                default => PaymentEventKind::Late,
            };

            $this->write($invoice, $kind, $share['payment_id'], $daysLate, $share['amount'], $share['paid_on']);

            if ($kind === PaymentEventKind::OnTime) {
                // Paid on time after all (often recorded late, or a backdated lease): the overdue flag was wrong.
                TenantPaymentEvent::query()
                    ->where('invoice_id', $invoice->id)
                    ->where('kind', PaymentEventKind::Overdue->value)
                    ->whereNull('reversed_at')
                    ->update(['reversed_at' => now()]);
            }
        }
    }

    /**
     * The invoice is overdue: record it once (one live overdue event per invoice), amount = what is still owed.
     */
    public function recordOverdue(Invoice $invoice, CarbonImmutable $today): void
    {
        if ($invoice->status !== InvoiceStatus::Overdue) {
            return;
        }

        $exists = TenantPaymentEvent::query()
            ->where('invoice_id', $invoice->id)
            ->where('kind', PaymentEventKind::Overdue->value)
            ->whereNull('reversed_at')
            ->exists();

        if ($exists) {
            return;
        }

        $day = $today->toDateString();
        $this->write($invoice, PaymentEventKind::Overdue, null, max(0, self::daysBetween($invoice->due_on->toDateString(), $day)), $invoice->outstanding()->amount, $day);
    }

    /**
     * A reversed payment's events stop counting. Rows are never deleted.
     */
    public function reverse(Payment $payment): void
    {
        TenantPaymentEvent::query()
            ->where('payment_id', $payment->id)
            ->whereNull('reversed_at')
            ->update(['reversed_at' => now()]);
    }

    private function write(Invoice $invoice, PaymentEventKind $kind, ?int $paymentId, int $daysLate, int $amount, string $occurredOn): void
    {
        $event = new TenantPaymentEvent;
        $event->forceFill([
            'landlord_id' => $invoice->landlord_id,
            'tenant_id' => $invoice->lease->tenant_id,
            'lease_id' => $invoice->lease_id,
            'invoice_id' => $invoice->id,
            'payment_id' => $paymentId,
            'kind' => $kind,
            'days_late' => $daysLate,
            'amount' => Money::of($amount, $invoice->total->currency),
            'occurred_on' => $occurredOn,
        ])->save();
    }

    /**
     * Whole days from $from to $to (both Y-m-d), parsed the same way so no timezone offset sneaks in.
     */
    private static function daysBetween(string $from, string $to): int
    {
        return (int) CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to), false);
    }
}
```

Create `app/Modules/Payments/Listeners/RecordOverdueEvents.php`:

```php
<?php

namespace App\Modules\Payments\Listeners;

use App\Modules\Billing\Events\OverdueInvoicesFound;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Payments\History\PaymentHistory;
use Carbon\CarbonImmutable;

/**
 * Runs inside the daily overdue transaction (lease locked). Idempotent: PaymentHistory skips invoices that already
 * have a live overdue event.
 */
final class RecordOverdueEvents
{
    public function __construct(private readonly PaymentHistory $history) {}

    public function handle(OverdueInvoicesFound $event): void
    {
        $today = CarbonImmutable::parse($event->today);

        foreach (Invoice::query()->with('lease')->whereKey($event->invoiceIds)->orderBy('id')->get() as $invoice) {
            $this->history->recordOverdue($invoice, $today);
        }
    }
}
```

In `app/Modules/Payments/PaymentsServiceProvider.php` add `use App\Modules\Billing\Events\OverdueInvoicesFound;` and `use App\Modules\Payments\Listeners\RecordOverdueEvents;`, and after `Event::listen(InvoicesIssued::class, AllocateAfterInvoicesIssued::class);` add:

```php
        Event::listen(OverdueInvoicesFound::class, RecordOverdueEvents::class);
```

- [ ] **Step 5: Write events from allocation and reversal**

Replace `app/Modules/Payments/Allocation/AllocateLeasePayments.php`:

```php
<?php

namespace App\Modules\Payments\Allocation;

use App\Modules\Billing\Enums\InvoiceLineType;
use App\Modules\Billing\Enums\InvoiceStatus;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\InvoiceLine;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\History\PaymentHistory;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentAllocation;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Applies unallocated money of succeeded payments (oldest paid_on, then id) to unpaid lines (invoice due_on, then
 * invoice id, then rent, dues, late fee, one-off, then line id; waived lines skipped). Incremental and idempotent.
 * Each payment's share of each invoice becomes one tenant payment event.
 */
final class AllocateLeasePayments
{
    public function __construct(private readonly PaymentHistory $history) {}

    public function handle(int $leaseId): void
    {
        DB::transaction(function () use ($leaseId): void {
            $lease = Lease::query()->whereKey($leaseId)->lockForUpdate()->firstOrFail();
            $currency = $lease->rent->currency;

            /** @var list<array{id: int, paid_on: string, left: int}> $credits */
            $credits = array_values(Payment::query()
                ->where('lease_id', $leaseId)
                ->where('status', PaymentStatus::Succeeded->value)
                ->withSum('allocations', 'amount')
                ->orderBy('paid_on')
                ->orderBy('id')
                ->get()
                ->map(fn (Payment $payment) => [
                    'id' => $payment->id,
                    'paid_on' => $payment->paid_on->toDateString(),
                    'left' => $payment->amount->amount - (int) $payment->getAttribute('allocations_sum_amount'),
                ])
                ->filter(fn (array $credit) => $credit['left'] > 0)
                ->all());

            if ($credits === []) {
                return;
            }

            $lines = InvoiceLine::query()
                ->select('invoice_lines.*')
                ->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')
                ->where('invoices.lease_id', $leaseId)
                ->whereIn('invoices.status', InvoiceStatus::unpaidValues())
                ->whereColumn('invoice_lines.paid_amount', '<', 'invoice_lines.amount')
                ->whereNull('invoice_lines.waived_at')
                ->orderBy('invoices.due_on')
                ->orderBy('invoices.id')
                ->orderByRaw(InvoiceLineType::orderSql('invoice_lines.type'))
                ->orderBy('invoice_lines.id')
                ->get();

            /** @var array<int, array<int, array{payment_id: int, paid_on: string, amount: int}>> $shares invoice id => payment id => share, in allocation order */
            $shares = [];
            $index = 0;
            $count = count($credits);

            foreach ($lines as $line) {
                $need = $line->amount->amount - $line->paid_amount->amount;
                $applied = 0;

                while ($need > 0 && $index < $count) {
                    $take = min($need, $credits[$index]['left']);
                    $paymentId = $credits[$index]['id'];

                    $allocation = new PaymentAllocation;
                    $allocation->forceFill([
                        'payment_id' => $paymentId,
                        'invoice_line_id' => $line->id,
                        'amount' => $take,
                    ])->save();

                    $shares[$line->invoice_id][$paymentId] ??= ['payment_id' => $paymentId, 'paid_on' => $credits[$index]['paid_on'], 'amount' => 0];
                    $shares[$line->invoice_id][$paymentId]['amount'] += $take;

                    $credits[$index]['left'] -= $take;
                    $need -= $take;
                    $applied += $take;

                    if ($credits[$index]['left'] === 0) {
                        $index++;
                    }
                }

                if ($applied > 0) {
                    $line->paid_amount = $line->paid_amount->add(Money::of($applied, $currency));
                    $line->save();
                }

                if ($index >= $count) {
                    break;
                }
            }

            foreach (Invoice::query()->with('lease')->whereKey(array_keys($shares))->orderBy('due_on')->orderBy('id')->get() as $invoice) {
                $invoice->syncPaid();
                $this->history->recordAllocation($invoice, array_values($shares[$invoice->id]));
            }
        });
    }
}
```

In `app/Modules/Payments/Actions/ReversePayment.php`:
- add `use App\Modules\Payments\History\PaymentHistory;` and `use App\Support\BusinessDate;`
- add the constructor parameter `private readonly PaymentHistory $history,` after `private readonly AllocateLeasePayments $allocate,`
- replace

```php
            $this->allocate->handle($lease->id);

            return $payment;
```

with

```php
            $this->history->reverse($payment);
            $this->allocate->handle($lease->id);

            // Invoices this payment had paid may be past due again: record overdue now, not at tonight's run.
            foreach (Invoice::query()->with('lease')->whereKey($invoiceIds)->orderBy('id')->get() as $invoice) {
                $this->history->recordOverdue($invoice, BusinessDate::today());
            }

            return $payment;
```

- [ ] **Step 6: Run tests to verify they pass**

Run: `php artisan migrate --env=testing && php artisan test --env=testing tests/Feature/Billing tests/Feature/Payments`
Expected: PASS.

- [ ] **Step 7: Lint, analyse, commit**

```bash
vendor/bin/pint --dirty
vendor/bin/phpstan analyse --memory-limit=1G
git add database/migrations/2026_12_09_000003_create_tenant_payment_events_table.php app/Modules/Payments tests/Feature/Payments/PaymentEventsTest.php
git commit -m "feat(payments): append-only tenant payment events from allocation, reversal and overdue"
```

---

### Task 6: Lease account, tenant lease and lease create pages

**Files:**
- Create: `resources/js/components/late-fee-fields.tsx`, `resources/js/components/billing/late-fee-settings.tsx`
- Modify: `app/Modules/Payments/Presenters/AccountRows.php`, `app/Modules/Payments/Http/Controllers/LeaseAccountController.php`, `app/Modules/Payments/Http/Controllers/TenantLeaseController.php`, `resources/js/types/billing.ts`, `resources/js/lib/billing.ts`, `resources/js/components/billing/invoice-list.tsx`, `resources/js/pages/leases/show.tsx`, `resources/js/pages/leases/create.tsx`, `resources/js/pages/tenant/lease.tsx`, `tests/Feature/Payments/LeaseAccountPageTest.php`, `tests/Feature/Payments/TenantLeasePageTest.php`
- Test: `tests/Feature/Payments/LeaseAccountPageTest.php`, `tests/Feature/Payments/TenantLeasePageTest.php`

**Interfaces:**
- Consumes: `LateFeeSettings::toProps()`, `LateFeeType::options()`, `LeasePolicy::manageLateFee` (Task 2), `InvoicePolicy::waiveLateFee`, route `invoice-lines.waive` (Task 4), route `leases.late-fee.update` (Task 2), `ProcessOverdueInvoices` (tests).
- Produces:
  - `AccountRows::invoice(Invoice, bool $canManage, bool $canWaive = false)`; each line gains `waived: bool`, `can_waive: bool`.
  - `leases/show` props: `lease.late_fee`, `late_fee_types`, `can.manage_late_fee`. `tenant/lease` props: `home.late_fee`.
  - TS types `LateFeeType`, `LateFeeSettings`; `InvoiceLineRow.waived`, `InvoiceLineRow.can_waive`; `LeaseDetail.late_fee`; `describeLateFee(fee)` in `@/lib/billing`.
  - Components `LateFeeFields` (`types`, `current?`, `errors`, `idPrefix`) and `LateFeeSettings` (`leaseId`, `lateFee`, `types`, `canManage`); `InvoiceList` prop `renderLineActions?: (line) => ReactNode`.

- [ ] **Step 1: Write the failing tests**

Add to `tests/Feature/Payments/LeaseAccountPageTest.php` the imports

```php
use App\Modules\Billing\Actions\ProcessOverdueInvoices;
use App\Modules\Billing\Models\InvoiceLine;
use App\Modules\Tenancy\Actions\UpdateLateFee;
use App\Modules\Tenancy\Data\LateFeeSettings;
use App\Modules\Tenancy\Enums\LateFeeType;
use App\Modules\Tenancy\Enums\LeasePeriod;
```

and the test:

```php
    public function test_page_shows_overdue_status_late_fee_lines_and_settings(): void
    {
        $landlord = $this->createLandlord();
        $landlord->forceFill(['invoice_lead_days' => 0])->save();
        $lease = Lease::factory()->for(Unit::factory()->for(Property::factory()->for($landlord)))->create([
            'period' => LeasePeriod::Monthly,
            'rent' => Money::of(10_000_000, 'NGN'),
        ]);
        app(UpdateLateFee::class)->handle($lease, new LateFeeSettings(LateFeeType::Flat, 500_000, 3, true));
        app(GenerateInvoices::class)->handle($lease);
        app(ProcessOverdueInvoices::class)->handle($lease);
        $fee = InvoiceLine::query()->where('type', 'late_fee')->firstOrFail();
        $leasesOnly = $this->createManager($landlord, ManagerScope::All, [LandlordPermission::TenantsView, LandlordPermission::LeasesManage])->manager;

        $this->actingAs($landlord->owner)->get(route('leases.show', $lease))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('invoices.0.status', 'overdue')
                ->where('invoices.0.status_label', 'Overdue')
                ->has('invoices.0.lines', 2)
                ->where('invoices.0.lines.0.can_waive', false)
                ->where('invoices.0.lines.1.type', 'late_fee')
                ->where('invoices.0.lines.1.waived', false)
                ->where('invoices.0.lines.1.can_waive', true)
                ->where('lease.late_fee.type', 'flat')
                ->where('lease.late_fee.amount_input', '5000.00')
                ->where('lease.late_fee.grace_days', 3)
                ->where('lease.late_fee.recurring', true)
                ->has('late_fee_types', 3)
                ->where('can.manage_late_fee', true));

        $this->actingAs($leasesOnly)->get(route('leases.show', $lease))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('invoices.0.lines.1.can_waive', false)
                ->where('can.manage_late_fee', false));

        $this->actingAs($landlord->owner)->post(route('invoice-lines.waive', $fee))->assertSessionHasNoErrors();

        $this->actingAs($landlord->owner)->get(route('leases.show', $lease))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('invoices.0.lines.1.waived', true)
                ->where('invoices.0.lines.1.can_waive', false)
                ->where('invoices.0.total.amount', 10_000_000));
    }
```

Add to `tests/Feature/Payments/TenantLeasePageTest.php` the imports

```php
use App\Modules\Billing\Actions\ProcessOverdueInvoices;
use App\Modules\Tenancy\Actions\UpdateLateFee;
use App\Modules\Tenancy\Data\LateFeeSettings;
use App\Modules\Tenancy\Enums\LateFeeType;
```

and the test:

```php
    public function test_tenant_sees_overdue_invoices_late_fees_and_the_late_fee_rule(): void
    {
        [$user, $lease] = $this->linkedLease();
        app(UpdateLateFee::class)->handle($lease, new LateFeeSettings(LateFeeType::Percent, 525, 0, false));
        app(GenerateInvoices::class)->handle($lease);
        app(ProcessOverdueInvoices::class)->handle($lease);

        $this->actingAs($user)->get(route('tenant.leases.show', $lease))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('home.late_fee.type', 'percent')
                ->where('home.late_fee.percent', '5.25')
                ->where('invoices.0.status', 'overdue')
                ->where('invoices.0.lines.1.type', 'late_fee')
                ->where('invoices.0.lines.1.amount.amount', 6_300_000)
                ->where('invoices.0.lines.1.can_waive', false));
    }
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test --env=testing tests/Feature/Payments/LeaseAccountPageTest.php tests/Feature/Payments/TenantLeasePageTest.php`
Expected: FAIL (`lease.late_fee`, `lines.*.waived` missing).

- [ ] **Step 3: Backend props**

In `app/Modules/Payments/Presenters/AccountRows.php` add `use App\Modules\Billing\Enums\InvoiceLineType;` and replace the `invoice()` method with:

```php
    /**
     * @param  bool  $canManage  void permission for this invoice (row policy)
     * @param  bool  $canWaive  late-fee waive permission for this invoice (row policy)
     * @return array<string, mixed>
     */
    public static function invoice(Invoice $invoice, bool $canManage, bool $canWaive = false): array
    {
        $void = $invoice->status === InvoiceStatus::Void;

        return [
            'id' => $invoice->id,
            'kind' => $invoice->kind->value,
            'period_start' => $invoice->period_start?->toDateString(),
            'period_end' => $invoice->period_end?->toDateString(),
            'due_on' => $invoice->due_on->toDateString(),
            'status' => $invoice->status->value,
            'status_label' => $invoice->status->label(),
            'total' => $invoice->total,
            'paid_amount' => $invoice->paid_amount,
            'outstanding' => $void ? Money::zero($invoice->total->currency) : $invoice->outstanding(),
            'lines' => $invoice->lines->map(fn (InvoiceLine $line) => [
                'id' => $line->id,
                'type' => $line->type->value,
                'type_label' => $line->type->label(),
                'name' => $line->name,
                'amount' => $line->amount,
                'paid_amount' => $line->paid_amount,
                'waived' => $line->isWaived(),
                'can_waive' => $canWaive
                    && ! $void
                    && $line->type === InvoiceLineType::LateFee
                    && ! $line->isWaived()
                    && $line->paid_amount->isZero(),
            ])->values()->all(),
            'can_void' => $canManage && ! $void && $invoice->paid_amount->isZero(),
        ];
    }
```

Replace `app/Modules/Payments/Http/Controllers/LeaseAccountController.php`:

```php
<?php

namespace App\Modules\Payments\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Billing\Models\ChargeTemplate;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Payments\Actions\CancelLease;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Presenters\AccountRows;
use App\Modules\Payments\Queries\LeaseAccountSummary;
use App\Modules\Tenancy\Enums\LateFeeType;
use App\Modules\Tenancy\Models\Lease;
use App\Support\BusinessDate;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class LeaseAccountController extends Controller
{
    public function show(Lease $lease, LeaseAccountSummary $summary): Response
    {
        Gate::authorize('view', $lease);

        $lease->loadMissing(['tenant', 'unit.property']);
        $canManageCharges = Gate::allows('create', [ChargeTemplate::class, $lease]);
        $canRecord = Gate::allows('create', [Payment::class, $lease]);
        $canViewPayments = Gate::allows('viewAny', Payment::class);
        $canCancel = Gate::allows('cancel', $lease) && CancelLease::refusal($lease) === null;

        return Inertia::render('leases/show', [
            'lease' => [
                'id' => $lease->id,
                'tenant' => ['id' => $lease->tenant->id, 'name' => $lease->tenant->name],
                'unit_label' => $lease->unit->label,
                'property_name' => $lease->unit->property->name,
                'starts_on' => $lease->starts_on->toDateString(),
                'ends_on' => $lease->ends_on->toDateString(),
                'terminated_on' => $lease->terminated_on?->toDateString(),
                'cancelled' => $lease->isCancelled(),
                'billing_starts_on' => $lease->billing_starts_on->toDateString(),
                'period_label' => $lease->period->label(),
                'rent' => $lease->rent,
                'status' => $lease->status->value,
                'status_label' => $lease->statusLabel(),
                'late_fee' => $lease->lateFee()->toProps($lease->rent->currency),
            ],
            'account' => $canViewPayments ? $summary->for($lease) : null,
            'invoices' => Invoice::query()
                ->where('lease_id', $lease->id)
                ->with('lines')
                ->orderByDesc('due_on')
                ->orderByDesc('id')
                ->get()
                // Row policies read the lease (and its unit): reuse the loaded one instead of a query per row.
                ->map(fn (Invoice $invoice) => AccountRows::invoice(
                    $invoice->setRelation('lease', $lease),
                    Gate::allows('voidInvoice', $invoice),
                    Gate::allows('waiveLateFee', $invoice),
                ))
                ->all(),
            'payments' => $canViewPayments
                ? Payment::query()
                    ->where('lease_id', $lease->id)
                    ->with('recordedBy')
                    ->orderByDesc('paid_on')
                    ->orderByDesc('id')
                    ->get()
                    ->map(fn (Payment $payment) => AccountRows::payment(
                        $payment->setRelation('lease', $lease),
                        internal: true,
                        canReverse: Gate::allows('reverse', $payment),
                    ))
                    ->all()
                : null,
            'templates' => ChargeTemplate::query()
                ->where('lease_id', $lease->id)
                ->orderBy('id')
                ->get()
                ->map(fn (ChargeTemplate $template) => AccountRows::template($template))
                ->all(),
            'late_fee_types' => LateFeeType::options(),
            'today' => BusinessDate::today()->toDateString(),
            'can' => [
                'manage_charges' => $canManageCharges,
                'record_payment' => $canRecord,
                'view_payments' => $canViewPayments,
                'cancel' => $canCancel,
                'manage_late_fee' => Gate::allows('manageLateFee', $lease),
            ],
        ]);
    }
}
```

In `app/Modules/Payments/Http/Controllers/TenantLeaseController.php`, in the `home` array replace

```php
                'status_label' => $lease->statusLabel(),
            ],
```

with

```php
                'status_label' => $lease->statusLabel(),
                'late_fee' => $lease->lateFee()->toProps($lease->rent->currency),
            ],
```

- [ ] **Step 4: Run backend tests**

Run: `php artisan test --env=testing tests/Feature/Payments`
Expected: PASS.

- [ ] **Step 5: Types and helpers**

In `resources/js/types/billing.ts`:
- in `InvoiceLineRow`, after `paid_amount: Money;` add

```ts
    waived: boolean;
    can_waive: boolean;
```

- in `LeaseDetail`, after `status_label: string;` add `late_fee: LateFeeSettings;`
- append:

```ts
export type LateFeeType = 'none' | 'flat' | 'percent';

export type LateFeeSettings = {
    type: LateFeeType;
    type_label: string;
    amount: Money | null;
    amount_input: string | null;
    percent: string | null;
    grace_days: number;
    recurring: boolean;
};
```

Replace `resources/js/lib/billing.ts`:

```ts
import { formatMoney } from '@/lib/money';
import type { InvoiceStatus, LateFeeSettings, PaymentStatus } from '@/types';

type BadgeVariant = 'default' | 'secondary' | 'destructive' | 'outline';

export const invoiceStatusVariant: Record<InvoiceStatus, BadgeVariant> = {
    open: 'secondary',
    partially_paid: 'secondary',
    paid: 'default',
    overdue: 'destructive',
    void: 'outline',
};

export const paymentStatusVariant: Record<PaymentStatus, BadgeVariant> = {
    succeeded: 'default',
    reversed: 'outline',
};

/** One sentence for a lease's late-fee rule, for landlords and tenants. */
export function describeLateFee(fee: LateFeeSettings): string {
    if (fee.type === 'none') {
        return 'No late fee.';
    }

    const amount =
        fee.type === 'flat' && fee.amount
            ? formatMoney(fee.amount)
            : `${fee.percent}% of the unpaid rent and dues`;
    const when =
        fee.grace_days === 0
            ? 'after its due date'
            : `${fee.grace_days} ${fee.grace_days === 1 ? 'day' : 'days'} after its due date`;
    const repeat = fee.recurring
        ? ', and again every rent period it stays unpaid'
        : '';

    return `${amount}, added if a rent invoice is still unpaid ${when}${repeat}.`;
}
```

- [ ] **Step 6: Late-fee form fields and settings section**

Create `resources/js/components/late-fee-fields.tsx`:

```tsx
import { useState } from 'react';
import InputError from '@/components/input-error';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type { LateFeeSettings, LateFeeType, Option } from '@/types';

type Props = {
    types: Option[];
    current?: LateFeeSettings;
    errors: Partial<Record<string, string>>;
    idPrefix: string;
};

const selectClass = 'h-9 rounded-md border bg-transparent px-3 text-sm';

/** Late-fee inputs for the new-lease form and the lease page dialog. Names match LateFeeRules. */
export default function LateFeeFields({
    types,
    current,
    errors,
    idPrefix,
}: Props) {
    const [type, setType] = useState<LateFeeType>(current?.type ?? 'none');
    const [recurring, setRecurring] = useState(current?.recurring ?? false);

    return (
        <div className="grid gap-4">
            <div className="grid gap-2">
                <Label htmlFor={`${idPrefix}-type`}>Late fee</Label>
                <select
                    id={`${idPrefix}-type`}
                    name="late_fee_type"
                    value={type}
                    onChange={(event) =>
                        setType(event.target.value as LateFeeType)
                    }
                    className={selectClass}
                >
                    {types.map((option) => (
                        <option key={option.value} value={option.value}>
                            {option.label}
                        </option>
                    ))}
                </select>
                <InputError message={errors.late_fee_type} />
            </div>
            {type === 'flat' && (
                <div className="grid gap-2">
                    <Label htmlFor={`${idPrefix}-amount`}>Amount (₦)</Label>
                    <Input
                        id={`${idPrefix}-amount`}
                        name="late_fee_amount"
                        inputMode="decimal"
                        defaultValue={current?.amount_input ?? ''}
                        placeholder="5,000"
                        required
                    />
                    <InputError message={errors.late_fee_amount} />
                </div>
            )}
            {type === 'percent' && (
                <div className="grid gap-2">
                    <Label htmlFor={`${idPrefix}-percent`}>
                        Percentage of unpaid rent and dues (%)
                    </Label>
                    <Input
                        id={`${idPrefix}-percent`}
                        name="late_fee_percent"
                        inputMode="decimal"
                        defaultValue={current?.percent ?? ''}
                        placeholder="5"
                        required
                    />
                    <InputError message={errors.late_fee_percent} />
                </div>
            )}
            {type !== 'none' && (
                <>
                    <div className="grid gap-2">
                        <Label htmlFor={`${idPrefix}-grace`}>
                            Grace days after the due date
                        </Label>
                        <Input
                            id={`${idPrefix}-grace`}
                            name="late_fee_grace_days"
                            type="number"
                            min={0}
                            max={60}
                            defaultValue={current?.grace_days ?? 0}
                        />
                        <InputError message={errors.late_fee_grace_days} />
                    </div>
                    <label className="flex items-center gap-2 text-sm">
                        <input
                            type="hidden"
                            name="late_fee_recurring"
                            value={recurring ? '1' : '0'}
                        />
                        <input
                            type="checkbox"
                            checked={recurring}
                            onChange={(event) =>
                                setRecurring(event.target.checked)
                            }
                        />
                        Add it again every rent period the invoice stays unpaid
                    </label>
                    <p className="text-sm text-muted-foreground">
                        Rent invoices only, checked every night. An invoice
                        already past its grace days gets the fee at the next
                        check, once for each rent period missed if it repeats.
                        Fees already added do not change.
                    </p>
                </>
            )}
        </div>
    );
}
```

Create `resources/js/components/billing/late-fee-settings.tsx`:

```tsx
import { Form } from '@inertiajs/react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import LateFeeFields from '@/components/late-fee-fields';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { describeLateFee } from '@/lib/billing';
import { update } from '@/routes/leases/late-fee';
import type { LateFeeSettings as Settings, Option } from '@/types';

type Props = {
    leaseId: number;
    lateFee: Settings;
    types: Option[];
    canManage: boolean;
};

export default function LateFeeSettings({
    leaseId,
    lateFee,
    types,
    canManage,
}: Props) {
    const [open, setOpen] = useState(false);

    return (
        <section className="space-y-2">
            <div className="flex items-center justify-between gap-2">
                <h2 className="text-lg font-semibold">Late fee</h2>
                {canManage && (
                    <Dialog open={open} onOpenChange={setOpen}>
                        <DialogTrigger asChild>
                            <Button type="button" variant="outline" size="sm">
                                Change
                            </Button>
                        </DialogTrigger>
                        <DialogContent>
                            <DialogTitle>Late fee</DialogTitle>
                            <DialogDescription>
                                Applies from the next nightly check. Fees
                                already on invoices do not change.
                            </DialogDescription>
                            <Form
                                {...update.form(leaseId)}
                                options={{ preserveScroll: true }}
                                onSuccess={() => setOpen(false)}
                                className="space-y-4"
                            >
                                {({ processing, errors }) => (
                                    <>
                                        <LateFeeFields
                                            types={types}
                                            current={lateFee}
                                            errors={errors}
                                            idPrefix="late-fee"
                                        />
                                        <InputError message={errors.lease} />
                                        <DialogFooter className="gap-2">
                                            <DialogClose asChild>
                                                <Button
                                                    type="button"
                                                    variant="secondary"
                                                >
                                                    Cancel
                                                </Button>
                                            </DialogClose>
                                            <Button disabled={processing}>
                                                Save
                                            </Button>
                                        </DialogFooter>
                                    </>
                                )}
                            </Form>
                        </DialogContent>
                    </Dialog>
                )}
            </div>
            <p
                className="text-sm text-muted-foreground"
                data-test="late-fee-description"
            >
                {describeLateFee(lateFee)}
            </p>
        </section>
    );
}
```

- [ ] **Step 7: Invoice list shows waived lines and line actions**

Replace `resources/js/components/billing/invoice-list.tsx`:

```tsx
import type { ReactNode } from 'react';
import { Badge } from '@/components/ui/badge';
import { invoiceStatusVariant } from '@/lib/billing';
import { formatMoney } from '@/lib/money';
import type { InvoiceLineRow, InvoiceRow } from '@/types';

type Props = {
    invoices: InvoiceRow[];
    renderActions?: (invoice: InvoiceRow) => ReactNode;
    renderLineActions?: (line: InvoiceLineRow) => ReactNode;
};

export default function InvoiceList({
    invoices,
    renderActions,
    renderLineActions,
}: Props) {
    if (invoices.length === 0) {
        return (
            <p className="text-sm text-muted-foreground">No invoices yet.</p>
        );
    }

    return (
        <div className="overflow-x-auto">
            <table className="w-full text-left text-sm">
                <thead className="border-b text-muted-foreground">
                    <tr>
                        <th className="py-2 font-medium">Due</th>
                        <th className="py-2 font-medium">For</th>
                        <th className="py-2 text-right font-medium">Total</th>
                        <th className="py-2 text-right font-medium">Paid</th>
                        <th className="py-2 font-medium">Status</th>
                        {renderActions && <th className="py-2 font-medium" />}
                    </tr>
                </thead>
                <tbody>
                    {invoices.map((invoice) => (
                        <tr
                            key={invoice.id}
                            className="border-b align-top"
                            data-test={`invoice-${invoice.id}`}
                        >
                            <td className="py-2">{invoice.due_on}</td>
                            <td className="py-2">
                                {invoice.period_start && (
                                    <div className="font-medium">
                                        {invoice.period_start} to{' '}
                                        {invoice.period_end}
                                    </div>
                                )}
                                <ul className="space-y-1 text-muted-foreground">
                                    {invoice.lines.map((line) => (
                                        <li
                                            key={line.id}
                                            className="flex flex-wrap items-center gap-2"
                                            data-test={`line-${line.id}`}
                                        >
                                            <span
                                                className={
                                                    line.waived
                                                        ? 'line-through'
                                                        : undefined
                                                }
                                            >
                                                {line.name}:{' '}
                                                {formatMoney(line.amount)}
                                            </span>
                                            {line.waived && (
                                                <Badge variant="outline">
                                                    Waived
                                                </Badge>
                                            )}
                                            {renderLineActions?.(line)}
                                        </li>
                                    ))}
                                </ul>
                            </td>
                            <td className="py-2 text-right">
                                {formatMoney(invoice.total)}
                            </td>
                            <td className="py-2 text-right">
                                {formatMoney(invoice.paid_amount)}
                            </td>
                            <td className="py-2">
                                <Badge
                                    variant={
                                        invoiceStatusVariant[invoice.status]
                                    }
                                >
                                    {invoice.status_label}
                                </Badge>
                            </td>
                            {renderActions && (
                                <td className="py-2 text-right">
                                    {renderActions(invoice)}
                                </td>
                            )}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
```

- [ ] **Step 8: Lease account page**

In `resources/js/pages/leases/show.tsx`:
- after `import InvoiceList from '@/components/billing/invoice-list';` add `import LateFeeSettings from '@/components/billing/late-fee-settings';`
- before `import { markVoid } from '@/routes/invoices';` add `import { waive } from '@/routes/invoice-lines';`
- in the `@/types` import list add `Option,` after `LeaseDetail,`
- in `Props`, after `templates: ChargeTemplateRow[];` add `late_fee_types: Option[];`, and in `can` after `cancel: boolean;` add `manage_late_fee: boolean;`
- in the component parameters, after `templates,` add `late_fee_types,`
- replace

```tsx
                    <InvoiceList
                        invoices={invoices}
                        renderActions={(invoice) =>
```

with

```tsx
                    <InvoiceList
                        invoices={invoices}
                        renderLineActions={(line) =>
                            line.can_waive ? (
                                <ConfirmAction
                                    form={waive.form(line.id)}
                                    triggerLabel="Waive"
                                    triggerSize="sm"
                                    variant="outline"
                                    confirmVariant="default"
                                    title="Waive this late fee?"
                                    description={`Removes the ${formatMoney(line.amount)} ${line.name.toLowerCase()} from the invoice. It is not added again.`}
                                    confirmLabel="Waive late fee"
                                    testId={`waive-line-${line.id}`}
                                />
                            ) : null
                        }
                        renderActions={(invoice) =>
```

- replace

```tsx
                <ChargeTemplates
```

with

```tsx
                <LateFeeSettings
                    leaseId={lease.id}
                    lateFee={lease.late_fee}
                    types={late_fee_types}
                    canManage={can.manage_late_fee}
                />

                <ChargeTemplates
```

- [ ] **Step 9: New lease form and tenant lease page**

In `resources/js/pages/leases/create.tsx`:
- add `import LateFeeFields from '@/components/late-fee-fields';` after `import InputError from '@/components/input-error';`
- in `Props`, after `billingStarts: Option[];` add `lateFeeTypes: Option[];` and `canSetLateFee: boolean;`
- in the component parameters, after `billingStarts,` add `lateFeeTypes,` and `canSetLateFee,`
- replace

```tsx
                            <InputError message={errors.billing_start} />
```

with

```tsx
                            <InputError message={errors.billing_start} />
                            {canSetLateFee && (
                                <fieldset className="grid gap-2">
                                    <legend className="mb-2 text-sm font-medium">
                                        Late fee (optional)
                                    </legend>
                                    <LateFeeFields
                                        types={lateFeeTypes}
                                        errors={errors}
                                        idPrefix="new-lease-late-fee"
                                    />
                                </fieldset>
                            )}
```

Replace `resources/js/pages/tenant/lease.tsx`:

```tsx
import { Head } from '@inertiajs/react';
import AccountSummary from '@/components/billing/account-summary';
import InvoiceList from '@/components/billing/invoice-list';
import PaymentList from '@/components/billing/payment-list';
import Heading from '@/components/heading';
import { describeLateFee } from '@/lib/billing';
import { formatMoney } from '@/lib/money';
import { homes as homesRoute } from '@/routes/tenant';
import type {
    Home,
    InvoiceRow,
    LateFeeSettings,
    LeaseAccount,
    PaymentRow,
} from '@/types';

type Props = {
    home: Home & { late_fee: LateFeeSettings };
    account: LeaseAccount;
    invoices: InvoiceRow[];
    payments: PaymentRow[];
};

export default function TenantLease({
    home,
    account,
    invoices,
    payments,
}: Props) {
    const title = `${home.property_name} · ${home.unit_label}`;

    return (
        <>
            <Head title={title} />
            <div className="space-y-8 p-4">
                <div className="space-y-1">
                    <Heading
                        title={title}
                        description={`${home.landlord_name} · ${formatMoney(home.rent)} ${home.period_label.toLowerCase()}`}
                    />
                    <p className="text-sm text-muted-foreground">
                        {home.cancelled
                            ? 'Cancelled by your landlord.'
                            : `${home.starts_on} to ${home.ends_on}`}
                    </p>
                    {home.late_fee.type !== 'none' && (
                        <p className="text-sm text-muted-foreground">
                            Late fee: {describeLateFee(home.late_fee)}
                        </p>
                    )}
                </div>

                <AccountSummary account={account} viewer="tenant" />

                <section className="space-y-4">
                    <h2 className="text-lg font-semibold">Invoices</h2>
                    <InvoiceList invoices={invoices} />
                </section>

                <section className="space-y-4">
                    <h2 className="text-lg font-semibold">Payments</h2>
                    <p className="text-sm text-muted-foreground">
                        Payments your landlord has recorded.
                    </p>
                    <PaymentList payments={payments} />
                </section>
            </div>
        </>
    );
}

TenantLease.layout = {
    breadcrumbs: [{ title: 'My homes', href: homesRoute() }],
};
```

- [ ] **Step 10: Verify the frontend**

```bash
php artisan wayfinder:generate --with-form
npx tsc --noEmit
npx vp check resources/js/components/late-fee-fields.tsx resources/js/components/billing resources/js/lib/billing.ts resources/js/types/billing.ts resources/js/pages/leases resources/js/pages/tenant/lease.tsx
npm run build
```

Expected: no TS or lint errors (re-run `vp check` with `--fix` if it only reports formatting); build succeeds.

- [ ] **Step 11: Lint, analyse, commit**

```bash
vendor/bin/pint --dirty
vendor/bin/phpstan analyse --memory-limit=1G
php artisan test --env=testing tests/Feature/Payments tests/Feature/Tenancy
git add app/Modules/Payments resources/js tests/Feature/Payments
git commit -m "feat(payments): overdue badge, late-fee lines, waive action and late-fee settings on lease pages"
```

---

### Task 7: Payment history on the tenant page

**Files:**
- Create: `app/Modules/Tenancy/Contracts/TenantPaymentHistory.php`, `app/Modules/Tenancy/Queries/NoPaymentHistory.php`, `app/Modules/Payments/Queries/TenantPaymentHistoryQuery.php`, `resources/js/components/billing/payment-history.tsx`, `tests/Feature/Payments/TenantPaymentHistoryTest.php`
- Modify: `app/Modules/Tenancy/TenancyServiceProvider.php`, `app/Modules/Payments/PaymentsServiceProvider.php`, `app/Modules/Tenancy/Http/Controllers/TenantController.php`, `resources/js/types/billing.ts`, `resources/js/pages/tenants/show.tsx`
- Test: `tests/Feature/Payments/TenantPaymentHistoryTest.php`, `tests/Feature/Tenancy`

**Interfaces:**
- Consumes: `TenantPaymentEvent`, `PaymentEventKind` (Task 5), `Lease::visibleTo()`, `AccessScope`.
- Produces:
  - Contract `Tenancy\Contracts\TenantPaymentHistory::for(Tenant, AccessScope): ?array` returning `array{on_time: int, late: int, average_days_late: string|null, events: list<array{id: int, kind: string, kind_label: string, days_late: int, amount: Money, occurred_on: string, lease_id: int, unit_label: string, property_name: string}>}`; null default `NoPaymentHistory`; Payments binds `TenantPaymentHistoryQuery` (`RECENT = 12`).
  - `tenants/show` prop `payment_history` (null unless the viewer has `payments.view`).
  - TS types `PaymentEventRow`, `PaymentHistory`; component `PaymentHistory` (`history`).

Why a contract: `Tenancy` must not import `Payments` (boundary test), and the tenant page lives in `Tenancy`. Same pattern as `Portfolio\Contracts\UnitOccupancy` bound by Tenancy. `PaymentsServiceProvider` registers after `TenancyServiceProvider` (`bootstrap/providers.php`), so its binding replaces the null default.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Payments/TenantPaymentHistoryTest.php`:

```php
<?php

namespace Tests\Feature\Payments;

use App\Modules\Billing\Actions\GenerateInvoices;
use App\Modules\Billing\Actions\ProcessOverdueInvoices;
use App\Modules\Payments\Actions\RecordOfflinePayment;
use App\Modules\Payments\Actions\ReversePayment;
use App\Modules\Payments\Models\Payment;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\ManagerScope;
use App\Modules\Portfolio\Models\Landlord;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\CreatesLandlords;
use Tests\Concerns\CreatesManagers;
use Tests\TestCase;

class TenantPaymentHistoryTest extends TestCase
{
    use CreatesLandlords, CreatesManagers, RefreshDatabase;

    private Landlord $landlord;

    private Tenant $tenant;

    private Property $home;

    protected function setUp(): void
    {
        parent::setUp();

        // Mar 10: January, February and March are issued (lead time 0).
        $this->travelTo(Carbon::parse('2027-03-10 10:00:00', 'Africa/Lagos'));
        $this->landlord = $this->createLandlord();
        $this->landlord->forceFill(['invoice_lead_days' => 0])->save();
        $this->tenant = Tenant::factory()->for($this->landlord)->create();
        $this->home = Property::factory()->for($this->landlord)->create(['name' => 'Palm Court']);
    }

    private function lease(Property $property, string $startsOn): Lease
    {
        $lease = Lease::factory()->for(Unit::factory()->for($property)->create(['label' => 'Flat 1']))->for($this->tenant)->create([
            'starts_on' => $startsOn,
            'ends_on' => '2027-12-31',
            'period' => LeasePeriod::Monthly,
            'rent' => Money::of(10_000_000, 'NGN'),
        ]);
        app(GenerateInvoices::class)->handle($lease);

        return $lease;
    }

    private function pay(Lease $lease, int $amount, string $paidOn): Payment
    {
        return app(RecordOfflinePayment::class)->handle($lease, Money::of($amount, 'NGN'), CarbonImmutable::parse($paidOn), null, null, $this->landlord->owner);
    }

    public function test_owner_sees_counts_average_days_late_and_recent_events(): void
    {
        $lease = $this->lease($this->home, '2027-01-01');
        $this->pay($lease, 10_000_000, '2027-01-05'); // January: late, 4 days
        $this->pay($lease, 10_000_000, '2027-02-01'); // February: on time
        $bounced = $this->pay($lease, 10_000_000, '2027-03-09'); // March: late, 8 days, then reversed
        app(ReversePayment::class)->handle($bounced, 'Bounced', $this->landlord->owner); // March overdue again: event
        $this->pay($lease, 4_000_000, '2027-03-10'); // March: part payment
        app(ProcessOverdueInvoices::class)->handle($lease); // March already has its overdue event

        $this->actingAs($this->landlord->owner)->get(route('tenants.show', $this->tenant))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('payment_history.on_time', 1)
                ->where('payment_history.late', 1)
                ->where('payment_history.average_days_late', '4.0')
                ->has('payment_history.events', 4)
                ->where('payment_history.events.0.kind', 'partial')
                ->where('payment_history.events.0.amount.amount', 4_000_000)
                ->where('payment_history.events.0.property_name', 'Palm Court')
                ->where('payment_history.events.0.unit_label', 'Flat 1')
                ->where('payment_history.events.1.kind', 'overdue')
                ->where('payment_history.events.1.kind_label', 'Overdue')
                ->where('payment_history.events.1.amount.amount', 10_000_000)
                ->where('payment_history.events.2.kind', 'on_time')
                ->where('payment_history.events.3.kind', 'late')
                ->where('payment_history.events.3.days_late', 4));
    }

    public function test_history_needs_payments_view_and_follows_property_scope(): void
    {
        $other = Property::factory()->for($this->landlord)->create();
        $visible = $this->lease($this->home, '2027-01-01');
        $hidden = $this->lease($other, '2027-01-01');
        $this->pay($visible, 10_000_000, '2027-01-01');
        $this->pay($hidden, 10_000_000, '2027-01-20');
        $noPayments = $this->createManager($this->landlord, ManagerScope::All, [LandlordPermission::TenantsView])->manager;
        $scoped = $this->createManager($this->landlord, ManagerScope::Selected, [LandlordPermission::TenantsView, LandlordPermission::PaymentsView], [$this->home])->manager;

        $this->actingAs($noPayments)->get(route('tenants.show', $this->tenant))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('payment_history', null));

        $this->actingAs($scoped)->get(route('tenants.show', $this->tenant))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('payment_history.on_time', 1)
                ->where('payment_history.late', 0)
                ->where('payment_history.average_days_late', null)
                ->has('payment_history.events', 1)
                ->where('payment_history.events.0.lease_id', $visible->id));
    }
}
```

Order of events in the first test (latest `occurred_on` first, then highest id): partial (Mar 10), overdue (Mar 10, recorded by the reversal before the part payment, so ₦100,000 owed), on time (Feb 1), late (Jan 5); the reversed March event is excluded.

- [ ] **Step 2: Run the test to verify it fails**

Run: `php artisan test --env=testing tests/Feature/Payments/TenantPaymentHistoryTest.php`
Expected: FAIL (`payment_history` prop missing).

- [ ] **Step 3: Contract, null default, Payments query**

Create `app/Modules/Tenancy/Contracts/TenantPaymentHistory.php`:

```php
<?php

namespace App\Modules\Tenancy\Contracts;

use App\Modules\Portfolio\Access\AccessScope;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Money;

/**
 * A tenant's payment behaviour, without Tenancy depending on the module that records it. Payments binds the
 * implementation; the default (NoPaymentHistory) returns null.
 */
interface TenantPaymentHistory
{
    /**
     * Events on leases $scope can see; reversed events are left out.
     *
     * @return array{on_time: int, late: int, average_days_late: string|null, events: list<array{id: int, kind: string, kind_label: string, days_late: int, amount: Money, occurred_on: string, lease_id: int, unit_label: string, property_name: string}>}|null
     */
    public function for(Tenant $tenant, AccessScope $scope): ?array;
}
```

Create `app/Modules/Tenancy/Queries/NoPaymentHistory.php`:

```php
<?php

namespace App\Modules\Tenancy\Queries;

use App\Modules\Portfolio\Access\AccessScope;
use App\Modules\Tenancy\Contracts\TenantPaymentHistory;
use App\Modules\Tenancy\Models\Tenant;

/**
 * Default when no module records payment history.
 */
final class NoPaymentHistory implements TenantPaymentHistory
{
    public function for(Tenant $tenant, AccessScope $scope): ?array
    {
        return null;
    }
}
```

Create `app/Modules/Payments/Queries/TenantPaymentHistoryQuery.php`:

```php
<?php

namespace App\Modules\Payments\Queries;

use App\Modules\Payments\Enums\PaymentEventKind;
use App\Modules\Payments\Models\TenantPaymentEvent;
use App\Modules\Portfolio\Access\AccessScope;
use App\Modules\Tenancy\Contracts\TenantPaymentHistory;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;

final class TenantPaymentHistoryQuery implements TenantPaymentHistory
{
    public const RECENT = 12;

    public function for(Tenant $tenant, AccessScope $scope): ?array
    {
        $events = TenantPaymentEvent::query()
            ->where('tenant_payment_events.landlord_id', $scope->landlordId)
            ->where('tenant_payment_events.tenant_id', $tenant->id)
            ->whereNull('tenant_payment_events.reversed_at')
            ->whereIn('tenant_payment_events.lease_id', Lease::query()->visibleTo($scope)->select('leases.id'));

        $late = (clone $events)->where('kind', PaymentEventKind::Late->value);
        $lateCount = (clone $late)->count();
        $lateDays = (int) (clone $late)->sum('days_late');

        return [
            'on_time' => (clone $events)->where('kind', PaymentEventKind::OnTime->value)->count(),
            'late' => $lateCount,
            // Display only (days, not money), one decimal.
            'average_days_late' => $lateCount === 0 ? null : number_format($lateDays / $lateCount, 1),
            'events' => array_values((clone $events)
                ->with('lease.unit.property')
                ->orderByDesc('occurred_on')
                ->orderByDesc('id')
                ->limit(self::RECENT)
                ->get()
                ->map(fn (TenantPaymentEvent $event) => [
                    'id' => $event->id,
                    'kind' => $event->kind->value,
                    'kind_label' => $event->kind->label(),
                    'days_late' => $event->days_late,
                    'amount' => $event->amount,
                    'occurred_on' => $event->occurred_on->toDateString(),
                    'lease_id' => $event->lease_id,
                    'unit_label' => $event->lease->unit->label,
                    'property_name' => $event->lease->unit->property->name,
                ])
                ->all()),
        ];
    }
}
```

In `app/Modules/Tenancy/TenancyServiceProvider.php` add `use App\Modules\Tenancy\Contracts\TenantPaymentHistory;` and `use App\Modules\Tenancy\Queries\NoPaymentHistory;`, and in `register()` after the `UnitOccupancy` binding add:

```php
        // Null default; the Payments module (registered later) binds the real history.
        $this->app->bind(TenantPaymentHistory::class, NoPaymentHistory::class);
```

In `app/Modules/Payments/PaymentsServiceProvider.php` add `use App\Modules\Payments\Queries\TenantPaymentHistoryQuery;` and `use App\Modules\Tenancy\Contracts\TenantPaymentHistory;`, and add before `boot()`:

```php
    public function register(): void
    {
        $this->app->bind(TenantPaymentHistory::class, TenantPaymentHistoryQuery::class);
    }
```

- [ ] **Step 4: Tenant page prop**

In `app/Modules/Tenancy/Http/Controllers/TenantController.php`:
- add `use App\Modules\Tenancy\Contracts\TenantPaymentHistory;`
- change `public function show(Request $request, Tenant $tenant): Response` to `public function show(Request $request, Tenant $tenant, TenantPaymentHistory $history): Response`
- replace

```php
            'invite' => $this->pendingInvite($tenant),
        ]);
```

in `show()` with

```php
            'invite' => $this->pendingInvite($tenant),
            // Payment behaviour is payment data: the payments list rule (tenants.view is already required here).
            'payment_history' => $scope->grants(LandlordPermission::PaymentsView) ? $history->for($tenant, $scope) : null,
        ]);
```

- [ ] **Step 5: Run backend tests**

Run: `php artisan test --env=testing tests/Feature/Payments/TenantPaymentHistoryTest.php tests/Feature/Tenancy tests/Feature/ModuleBoundaryTest.php`
Expected: PASS.

- [ ] **Step 6: Frontend**

Append to `resources/js/types/billing.ts`:

```ts
export type PaymentEventRow = {
    id: number;
    kind: 'on_time' | 'late' | 'partial' | 'overdue';
    kind_label: string;
    days_late: number;
    amount: Money;
    occurred_on: string;
    lease_id: number;
    unit_label: string;
    property_name: string;
};

export type PaymentHistory = {
    on_time: number;
    late: number;
    average_days_late: string | null;
    events: PaymentEventRow[];
};
```

Create `resources/js/components/billing/payment-history.tsx`:

```tsx
import { Link } from '@inertiajs/react';
import { Badge } from '@/components/ui/badge';
import { formatMoney } from '@/lib/money';
import { show as showLease } from '@/routes/leases';
import type { PaymentEventRow, PaymentHistory as History } from '@/types';

const kindVariant: Record<
    PaymentEventRow['kind'],
    'default' | 'secondary' | 'destructive' | 'outline'
> = {
    on_time: 'default',
    late: 'secondary',
    partial: 'outline',
    overdue: 'destructive',
};

export default function PaymentHistory({ history }: { history: History }) {
    return (
        <section className="space-y-3">
            <h2 className="text-lg font-semibold">Payment history</h2>
            <p className="text-sm text-muted-foreground">
                {history.on_time} paid on time · {history.late} paid late
                {history.average_days_late !== null &&
                    ` · ${history.average_days_late} days late on average`}
            </p>
            {history.events.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    No payments yet.
                </p>
            ) : (
                <ul className="divide-y rounded-md border text-sm">
                    {history.events.map((event) => (
                        <li
                            key={event.id}
                            className="flex flex-wrap items-center justify-between gap-2 p-3"
                        >
                            <div className="flex items-center gap-2">
                                <Badge variant={kindVariant[event.kind]}>
                                    {event.kind_label}
                                </Badge>
                                <Link
                                    href={showLease(event.lease_id)}
                                    className="text-muted-foreground hover:underline"
                                >
                                    {event.property_name} · {event.unit_label}
                                </Link>
                            </div>
                            <div className="flex items-center gap-3 tabular-nums">
                                <span>{formatMoney(event.amount)}</span>
                                {event.days_late > 0 && (
                                    <span className="text-muted-foreground">
                                        {event.days_late}{' '}
                                        {event.days_late === 1 ? 'day' : 'days'}{' '}
                                        late
                                    </span>
                                )}
                                <span className="text-muted-foreground">
                                    {event.occurred_on}
                                </span>
                            </div>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}
```

In `resources/js/pages/tenants/show.tsx`:
- add `import PaymentHistory from '@/components/billing/payment-history';` before `import ConfirmAction from '@/components/confirm-action';`
- replace `import type { LeaseRow, TenantDetail, TenantInvite } from '@/types';` with

```tsx
import type {
    LeaseRow,
    PaymentHistory as History,
    TenantDetail,
    TenantInvite,
} from '@/types';
```

- in `Props`, after `invite: TenantInvite | null;` add `payment_history: History | null;`
- change `export default function TenantsShow({ tenant, leases, invite, can }: Props) {` to

```tsx
export default function TenantsShow({
    tenant,
    leases,
    invite,
    payment_history,
    can,
}: Props) {
```

- replace the last

```tsx
                </section>
            </div>
        </>
    );
}
```

with

```tsx
                </section>

                {payment_history && (
                    <PaymentHistory history={payment_history} />
                )}
            </div>
        </>
    );
}
```

- [ ] **Step 7: Verify and commit**

```bash
npx tsc --noEmit
npx vp check resources/js/components/billing/payment-history.tsx resources/js/pages/tenants/show.tsx resources/js/types/billing.ts
vendor/bin/pint --dirty
vendor/bin/phpstan analyse --memory-limit=1G
git add app/Modules/Tenancy app/Modules/Payments resources/js tests/Feature/Payments/TenantPaymentHistoryTest.php
git commit -m "feat(payments): tenant payment history on the tenant page"
```

---

### Task 8: Collections dashboard

**Files:**
- Create: `app/Modules/Payments/Queries/CollectionsOverview.php`, `tests/Feature/Payments/CollectionsDashboardTest.php`
- Modify: `app/Modules/Billing/Models/Invoice.php` (`scopeVisibleTo`), `app/Http/Controllers/DashboardController.php`, `resources/js/types/billing.ts`, `resources/js/pages/landlord/dashboard.tsx`
- Test: `tests/Feature/Payments/CollectionsDashboardTest.php`, `tests/Feature/LandlordDashboardTest.php` (unchanged, must stay green)

**Interfaces:**
- Consumes: `InvoiceStatus::unpaidValues()`, `Payment::visibleTo()`, `Lease::visibleTo()`, `PaymentPolicy::viewAny`, `LandlordOverview` (vacant units, unchanged).
- Produces:
  - `Invoice::scopeVisibleTo(Builder, AccessScope)` (same shape as `Payment::visibleTo`).
  - `CollectionsOverview::for(AccessScope): array{month: array{label: string, expected: Money, collected: Money}, year: array{label: string, expected: Money, collected: Money}, overdue_total: Money, overdue_leases: int, overdue: list<array{lease_id: int, tenant_name: string, unit_label: string, property_name: string, outstanding: Money, days_late: int}>}`; `OVERDUE_LIST_SIZE = 10`.
  - Dashboard prop `collections` (null without `tenants.view` + `payments.view`); TS type `CollectionsOverview`.

Overdue here is computed from `due_on < today` and an unpaid status, so the dashboard never shows the 00:00 to 00:15 status lag.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Payments/CollectionsDashboardTest.php`:

```php
<?php

namespace Tests\Feature\Payments;

use App\Modules\Billing\Actions\CreateOneOffCharge;
use App\Modules\Billing\Actions\GenerateInvoices;
use App\Modules\Billing\Actions\VoidInvoice;
use App\Modules\Payments\Actions\RecordOfflinePayment;
use App\Modules\Payments\Actions\ReversePayment;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\ManagerScope;
use App\Modules\Portfolio\Models\Landlord;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\CreatesLandlords;
use Tests\Concerns\CreatesManagers;
use Tests\TestCase;

class CollectionsDashboardTest extends TestCase
{
    use CreatesLandlords, CreatesManagers, RefreshDatabase;

    private Landlord $landlord;

    private Property $palmCourt;

    private Lease $monthly;

    private Lease $annual;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-03-10 10:00:00', 'Africa/Lagos'));
        $this->landlord = $this->createLandlord();
        $this->landlord->forceFill(['invoice_lead_days' => 0])->save();
        $this->palmCourt = Property::factory()->for($this->landlord)->create(['name' => 'Palm Court']);
        $lekki = Property::factory()->for($this->landlord)->create(['name' => 'Lekki Gardens']);

        // Monthly ₦100,000 from Jan 1: Jan, Feb and Mar invoiced.
        $this->monthly = $this->lease($this->palmCourt, 'Flat 1', 'Ada', [
            'starts_on' => '2027-01-01', 'ends_on' => '2027-12-31', 'period' => LeasePeriod::Monthly, 'rent' => Money::of(10_000_000, 'NGN'),
        ]);
        // Yearly ₦1,200,000 from Feb 15: one invoice due Feb 15.
        $this->annual = $this->lease($lekki, 'B2', 'Bola', [
            'starts_on' => '2027-02-15', 'ends_on' => '2028-02-14', 'period' => LeasePeriod::Annual, 'rent' => Money::of(120_000_000, 'NGN'),
        ]);

        $owner = $this->landlord->owner;
        $pay = fn (int $amount, string $paidOn) => app(RecordOfflinePayment::class)->handle($this->monthly, Money::of($amount, 'NGN'), CarbonImmutable::parse($paidOn), null, null, $owner);
        $pay(15_000_000, '2027-02-05'); // January, half of February
        $pay(5_000_000, '2027-03-02'); // rest of February
        app(ReversePayment::class)->handle($pay(1_000_000, '2027-03-03'), 'Bounced', $owner); // not collected
        $charge = app(CreateOneOffCharge::class)->handle($this->monthly, 'Repair', Money::of(2_000_000, 'NGN'), CarbonImmutable::parse('2027-03-20'));
        app(VoidInvoice::class)->handle($charge, $owner); // not expected

        // Another landlord's money never shows.
        $stranger = $this->createLandlord();
        $stranger->forceFill(['invoice_lead_days' => 0])->save();
        $this->lease(Property::factory()->for($stranger)->create(), 'X', 'Stranger', ['period' => LeasePeriod::Monthly, 'starts_on' => '2027-03-01', 'ends_on' => '2027-12-31']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function lease(Property $property, string $unit, string $tenant, array $attributes): Lease
    {
        $lease = Lease::factory()
            ->for(Unit::factory()->for($property)->create(['label' => $unit]))
            ->for(Tenant::factory()->for($property->landlord)->create(['name' => $tenant]))
            ->create($attributes);
        app(GenerateInvoices::class)->handle($lease);

        return $lease;
    }

    public function test_owner_sees_expected_vs_collected_and_the_overdue_list(): void
    {
        $this->actingAs($this->landlord->owner)->get(route('dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('landlord/dashboard')
                ->where('collections.month.label', 'March 2027')
                ->where('collections.month.expected.amount', 10_000_000)
                ->where('collections.month.collected.amount', 5_000_000)
                ->where('collections.year.label', '2027')
                ->where('collections.year.expected.amount', 150_000_000)
                ->where('collections.year.collected.amount', 20_000_000)
                ->where('collections.overdue_total.amount', 130_000_000)
                ->where('collections.overdue_leases', 2)
                ->has('collections.overdue', 2)
                ->where('collections.overdue.0.lease_id', $this->annual->id)
                ->where('collections.overdue.0.tenant_name', 'Bola')
                ->where('collections.overdue.0.property_name', 'Lekki Gardens')
                ->where('collections.overdue.0.unit_label', 'B2')
                ->where('collections.overdue.0.outstanding.amount', 120_000_000)
                ->where('collections.overdue.0.days_late', 23)
                ->where('collections.overdue.1.lease_id', $this->monthly->id)
                ->where('collections.overdue.1.days_late', 9)
                ->where('overview.vacant_units', 0));
    }

    public function test_managers_see_their_properties_only_and_need_payments_view(): void
    {
        $scoped = $this->createManager($this->landlord, ManagerScope::Selected, [LandlordPermission::TenantsView, LandlordPermission::PaymentsView], [$this->palmCourt])->manager;
        $noPayments = $this->createManager($this->landlord, ManagerScope::All, [LandlordPermission::TenantsView])->manager;

        $this->actingAs($scoped)->get(route('dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('collections.month.expected.amount', 10_000_000)
                ->where('collections.month.collected.amount', 5_000_000)
                ->where('collections.year.expected.amount', 30_000_000)
                ->where('collections.year.collected.amount', 20_000_000)
                ->where('collections.overdue_total.amount', 10_000_000)
                ->where('collections.overdue_leases', 1)
                ->has('collections.overdue', 1)
                ->where('collections.overdue.0.lease_id', $this->monthly->id));

        $this->actingAs($noPayments)->get(route('dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('landlord/dashboard')
                ->where('collections', null)
                ->has('overview'));
    }
}
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `php artisan test --env=testing tests/Feature/Payments/CollectionsDashboardTest.php`
Expected: FAIL (`collections` prop missing).

- [ ] **Step 3: Invoice visibility scope and the overview query**

In `app/Modules/Billing/Models/Invoice.php` add imports `use App\Modules\Portfolio\Access\AccessScope;` and `use Illuminate\Database\Eloquent\Builder;`, and add:

```php
    /**
     * Invoices on leases the scope can see.
     *
     * @param  Builder<Invoice>  $query
     */
    public function scopeVisibleTo(Builder $query, AccessScope $scope): void
    {
        $query->where('invoices.landlord_id', $scope->landlordId);

        if (! $scope->coversAllProperties()) {
            $query->whereIn('invoices.lease_id', Lease::query()->visibleTo($scope)->select('leases.id'));
        }
    }
```

Create `app/Modules/Payments/Queries/CollectionsOverview.php`:

```php
<?php

namespace App\Modules\Payments\Queries;

use App\Modules\Billing\Enums\InvoiceStatus;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Portfolio\Access\AccessScope;
use App\Modules\Portfolio\Models\Landlord;
use App\Modules\Tenancy\Models\Lease;
use App\Support\BusinessDate;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Collections numbers for the landlord dashboard (pending Margaret, decision 8), limited to what the scope can see,
 * in the landlord's currency.
 */
final class CollectionsOverview
{
    public const OVERDUE_LIST_SIZE = 10;

    /**
     * @return array{month: array{label: string, expected: Money, collected: Money}, year: array{label: string, expected: Money, collected: Money}, overdue_total: Money, overdue_leases: int, overdue: list<array{lease_id: int, tenant_name: string, unit_label: string, property_name: string, outstanding: Money, days_late: int}>}
     */
    public function for(AccessScope $scope): array
    {
        $today = BusinessDate::today();
        $currency = (string) Landlord::query()->whereKey($scope->landlordId)->value('currency');
        $month = [$today->startOfMonth()->toDateString(), $today->endOfMonth()->toDateString()];
        $year = [$today->startOfYear()->toDateString(), $today->endOfYear()->toDateString()];

        $overdue = Invoice::query()
            ->visibleTo($scope)
            ->where('invoices.currency', $currency)
            ->whereIn('invoices.status', InvoiceStatus::unpaidValues())
            ->where('invoices.due_on', '<', $today->toDateString());

        return [
            'month' => [
                'label' => $today->format('F Y'),
                'expected' => $this->expected($scope, $currency, $month),
                'collected' => $this->collected($scope, $currency, $month),
            ],
            'year' => [
                'label' => $today->format('Y'),
                'expected' => $this->expected($scope, $currency, $year),
                'collected' => $this->collected($scope, $currency, $year),
            ],
            'overdue_total' => Money::of((int) (clone $overdue)->sum(DB::raw('invoices.total - invoices.paid_amount')), $currency),
            'overdue_leases' => (clone $overdue)->distinct()->count('invoices.lease_id'),
            'overdue' => $this->overdueLeases(clone $overdue, $currency, $today),
        ];
    }

    /**
     * Totals of non-void invoices due in the range (late fees included, waived fees not).
     *
     * @param  array{string, string}  $range
     */
    private function expected(AccessScope $scope, string $currency, array $range): Money
    {
        $sum = Invoice::query()
            ->visibleTo($scope)
            ->where('invoices.currency', $currency)
            ->where('invoices.status', '!=', InvoiceStatus::Void->value)
            ->whereBetween('invoices.due_on', $range)
            ->sum('invoices.total');

        return Money::of((int) $sum, $currency);
    }

    /**
     * Succeeded payments received in the range; reversed payments are not collected.
     *
     * @param  array{string, string}  $range
     */
    private function collected(AccessScope $scope, string $currency, array $range): Money
    {
        $sum = Payment::query()
            ->visibleTo($scope)
            ->where('payments.currency', $currency)
            ->where('payments.status', PaymentStatus::Succeeded->value)
            ->whereBetween('payments.paid_on', $range)
            ->sum('payments.amount');

        return Money::of((int) $sum, $currency);
    }

    /**
     * Leases with the oldest overdue invoice first.
     *
     * @param  Builder<Invoice>  $overdue
     * @return list<array{lease_id: int, tenant_name: string, unit_label: string, property_name: string, outstanding: Money, days_late: int}>
     */
    private function overdueLeases(Builder $overdue, string $currency, CarbonImmutable $today): array
    {
        $rows = $overdue->toBase()
            ->selectRaw('invoices.lease_id, sum(invoices.total - invoices.paid_amount) as outstanding, min(invoices.due_on) as oldest_due_on')
            ->groupBy('invoices.lease_id')
            ->orderBy('oldest_due_on')
            ->orderBy('invoices.lease_id')
            ->limit(self::OVERDUE_LIST_SIZE)
            ->get();

        $leases = Lease::query()
            ->with(['tenant', 'unit.property'])
            ->whereKey($rows->pluck('lease_id')->all())
            ->get()
            ->keyBy('id');
        // Both sides parsed from Y-m-d strings so the Lagos offset never shaves a day.
        $day = CarbonImmutable::parse($today->toDateString());

        return array_values($rows->map(function (object $row) use ($leases, $currency, $day): array {
            /** @var Lease $lease */
            $lease = $leases[(int) $row->lease_id];

            return [
                'lease_id' => $lease->id,
                'tenant_name' => $lease->tenant->name,
                'unit_label' => $lease->unit->label,
                'property_name' => $lease->unit->property->name,
                'outstanding' => Money::of((int) $row->outstanding, $currency),
                'days_late' => (int) CarbonImmutable::parse(substr((string) $row->oldest_due_on, 0, 10))->diffInDays($day),
            ];
        })->all());
    }
}
```

- [ ] **Step 4: Dashboard controller**

Replace `app/Http/Controllers/DashboardController.php`:

```php
<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Modules\Identity\Enums\Role;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Queries\CollectionsOverview;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Access\LandlordContext;
use App\Modules\Tenancy\Queries\LandlordOverview;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(
        Request $request,
        LandlordContext $context,
        LandlordAccess $access,
        LandlordOverview $overview,
        CollectionsOverview $collections,
    ): Response|RedirectResponse {
        $user = $request->user();
        $role = $user instanceof User ? $user->activeRole() : null;

        if ($role === Role::Tenant) {
            return to_route('tenant.homes');
        }

        if ($user instanceof User && ($role === Role::Landlord || $role === Role::Manager)) {
            if ($context->resolve($request) === null) {
                return to_route('landlord-context.edit');
            }

            $scope = $access->forUserOrFail($user);

            return Inertia::render('landlord/dashboard', [
                'overview' => $overview->for($scope),
                // Money figures name tenants: same rule as the payments list (tenants.view + payments.view).
                'collections' => Gate::allows('viewAny', Payment::class) ? $collections->for($scope) : null,
            ]);
        }

        return Inertia::render('dashboard');
    }
}
```

- [ ] **Step 5: Run backend tests**

Run: `php artisan test --env=testing tests/Feature/Payments/CollectionsDashboardTest.php tests/Feature/LandlordDashboardTest.php tests/Feature/DashboardTest.php`
Expected: PASS.

- [ ] **Step 6: Frontend**

Append to `resources/js/types/billing.ts`:

```ts
export type CollectionsPeriod = {
    label: string;
    expected: Money;
    collected: Money;
};

export type CollectionsOverview = {
    month: CollectionsPeriod;
    year: CollectionsPeriod;
    overdue_total: Money;
    overdue_leases: number;
    overdue: {
        lease_id: number;
        tenant_name: string;
        unit_label: string;
        property_name: string;
        outstanding: Money;
        days_late: number;
    }[];
};
```

Replace `resources/js/pages/landlord/dashboard.tsx`:

```tsx
import { Head, Link, usePage } from '@inertiajs/react';
import Heading from '@/components/heading';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { formatMoney } from '@/lib/money';
import { dashboard } from '@/routes';
import { show as showLease } from '@/routes/leases';
import { index as propertiesIndex } from '@/routes/properties';
import { show as showTenant } from '@/routes/tenants';
import type { CollectionsOverview, CollectionsPeriod } from '@/types';

type Overview = {
    properties: number;
    units: number;
    occupied_units: number;
    vacant_units: number;
    tenants: number;
    offline_tenants: number;
    active_leases: number;
    can_view_tenants: boolean;
    ending_soon: {
        lease_id: number;
        tenant_id: number;
        tenant_name: string;
        unit_label: string;
        property_name: string;
        ends_on: string;
    }[];
};

function Stat({
    label,
    value,
    hint,
}: {
    label: string;
    value: number;
    hint?: string;
}) {
    return (
        <Card>
            <CardHeader className="pb-2">
                <CardTitle className="text-sm font-medium text-muted-foreground">
                    {label}
                </CardTitle>
            </CardHeader>
            <CardContent>
                <div className="text-3xl font-semibold tabular-nums">
                    {value}
                </div>
                {hint && (
                    <p className="mt-1 text-xs text-muted-foreground">{hint}</p>
                )}
            </CardContent>
        </Card>
    );
}

function PeriodCard({ period }: { period: CollectionsPeriod }) {
    return (
        <Card>
            <CardHeader className="pb-2">
                <CardTitle className="text-sm font-medium text-muted-foreground">
                    {period.label}
                </CardTitle>
            </CardHeader>
            <CardContent className="space-y-1">
                <div className="text-2xl font-semibold tabular-nums">
                    {formatMoney(period.collected)}
                </div>
                <p className="text-xs text-muted-foreground">
                    received · {formatMoney(period.expected)} due
                </p>
            </CardContent>
        </Card>
    );
}

function Collections({ collections }: { collections: CollectionsOverview }) {
    return (
        <section className="space-y-4">
            <h2 className="text-lg font-semibold">Collections</h2>
            <div className="grid gap-4 sm:grid-cols-3">
                <PeriodCard period={collections.month} />
                <PeriodCard period={collections.year} />
                <Card>
                    <CardHeader className="pb-2">
                        <CardTitle className="text-sm font-medium text-muted-foreground">
                            Overdue
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-1">
                        <div className="text-2xl font-semibold tabular-nums">
                            {formatMoney(collections.overdue_total)}
                        </div>
                        <p className="text-xs text-muted-foreground">
                            on {collections.overdue_leases}{' '}
                            {collections.overdue_leases === 1
                                ? 'lease'
                                : 'leases'}
                        </p>
                    </CardContent>
                </Card>
            </div>
            {collections.overdue.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    Nothing overdue.
                </p>
            ) : (
                <ul className="divide-y rounded-md border text-sm">
                    {collections.overdue.map((row) => (
                        <li
                            key={row.lease_id}
                            className="flex items-center justify-between gap-4 p-3"
                        >
                            <div>
                                <Link
                                    href={showLease(row.lease_id)}
                                    className="font-medium hover:underline"
                                >
                                    {row.tenant_name}
                                </Link>
                                <div className="text-muted-foreground">
                                    {row.property_name} · {row.unit_label}
                                </div>
                            </div>
                            <div className="text-right tabular-nums">
                                <div>{formatMoney(row.outstanding)}</div>
                                <div className="text-muted-foreground">
                                    {row.days_late}{' '}
                                    {row.days_late === 1 ? 'day' : 'days'} late
                                </div>
                            </div>
                        </li>
                    ))}
                </ul>
            )}
            {collections.overdue_leases > collections.overdue.length && (
                <p className="text-xs text-muted-foreground">
                    Showing the {collections.overdue.length} longest overdue.
                </p>
            )}
        </section>
    );
}

export default function LandlordDashboard({
    overview,
    collections,
}: {
    overview: Overview;
    collections: CollectionsOverview | null;
}) {
    const isManager = usePage().props.auth.activeRole === 'manager';

    return (
        <>
            <Head title="Dashboard" />
            <div className="space-y-6 p-4">
                <Heading title="Overview" />

                {overview.properties === 0 && isManager ? (
                    <p className="text-sm text-muted-foreground">
                        No properties assigned to you yet.
                    </p>
                ) : overview.properties === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        No properties yet.{' '}
                        <Link href={propertiesIndex()} className="underline">
                            Go to properties
                        </Link>
                        .
                    </p>
                ) : (
                    <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        <Stat label="Properties" value={overview.properties} />
                        <Stat
                            label="Units"
                            value={overview.units}
                            hint={`${overview.vacant_units} vacant`}
                        />
                        <Stat
                            label="Occupied"
                            value={overview.occupied_units}
                            hint={`${overview.active_leases} active leases`}
                        />
                        {overview.can_view_tenants && (
                            <Stat
                                label="Tenants"
                                value={overview.tenants}
                                hint={`${overview.offline_tenants} offline`}
                            />
                        )}
                    </div>
                )}

                {collections && <Collections collections={collections} />}

                {overview.can_view_tenants && (
                    <section className="space-y-2">
                        <h2 className="text-lg font-semibold">
                            Leases ending in the next 60 days
                        </h2>
                        {overview.ending_soon.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                None.
                            </p>
                        ) : (
                            <ul className="divide-y rounded-md border text-sm">
                                {overview.ending_soon.map((lease) => (
                                    <li
                                        key={lease.lease_id}
                                        className="flex items-center justify-between p-3"
                                    >
                                        <div>
                                            <Link
                                                href={showTenant(
                                                    lease.tenant_id,
                                                )}
                                                className="font-medium hover:underline"
                                            >
                                                {lease.tenant_name}
                                            </Link>
                                            <div className="text-muted-foreground">
                                                {lease.property_name} ·{' '}
                                                {lease.unit_label}
                                            </div>
                                        </div>
                                        <div className="tabular-nums">
                                            {lease.ends_on}
                                        </div>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </section>
                )}
            </div>
        </>
    );
}

LandlordDashboard.layout = {
    breadcrumbs: [{ title: 'Dashboard', href: dashboard() }],
};
```

- [ ] **Step 7: Verify and commit**

```bash
npx tsc --noEmit
npx vp check resources/js/pages/landlord/dashboard.tsx resources/js/types/billing.ts
vendor/bin/pint --dirty
vendor/bin/phpstan analyse --memory-limit=1G
git add app/Http/Controllers/DashboardController.php app/Modules/Billing/Models/Invoice.php app/Modules/Payments/Queries/CollectionsOverview.php resources/js tests/Feature/Payments/CollectionsDashboardTest.php
git commit -m "feat(payments): collections numbers and overdue list on the landlord dashboard"
```

---

### Task 9: Ledger invariants, route inventory, final verification

**Files:**
- Modify: `tests/Concerns/AssertsLedgerInvariants.php` (full replacement), `tests/Feature/Payments/LedgerInvariantTest.php` (full replacement), `tests/Feature/RouteInventoryTest.php`
- Test: whole suite

**Interfaces:**
- Consumes: everything above: `UpdateLateFee`, `LateFeeSettings`, `invoices:mark-overdue`, `WaiveLateFee`, `TenantPaymentEvent`, plus the 3a actions.
- Produces:
  - `assertLeaseLedgerMatchesInvoices()` also proves: receivable == unpaid (open, part paid, overdue) invoice balances - unallocated credit with late fees and waivers; every invoice total == sum of its unwaived lines; late fees only on period invoices; overdue only when owed and past due; live payment-event amounts == live allocations; reversed payments have no live events.
  - The randomized suite adds the nightly `invoices:mark-overdue` run (exit code asserted, `Exceptions::assertNothingReported()` at the end, so a swallowed per-lease failure fails the test), random late-fee settings changes and random waivers, and checks coverage of each.
  - Route inventory covers `leases.late-fee.update` and `invoice-lines.waive`.

`ModuleBoundaryTest` needs no new data set: the new Billing files (`LateFees`, `ProcessOverdueInvoices`, `OverdueInvoicesFound`) are checked by "Billing does not import Payments", the new Tenancy files (`TenantPaymentHistory` contract, `LateFeeSettings`, `NoPaymentHistory`) by "Tenancy does not import money modules", and Payments may import both. Running it is part of Step 4.

- [ ] **Step 1: Extend the invariants**

Replace `tests/Concerns/AssertsLedgerInvariants.php`:

```php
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
```

- [ ] **Step 2: Extend the randomized suite**

Replace `tests/Feature/Payments/LedgerInvariantTest.php`:

```php
<?php

namespace Tests\Feature\Payments;

use App\Models\User;
use App\Modules\Billing\Accounting\LeaseAccounts;
use App\Modules\Billing\Actions\CreateOneOffCharge;
use App\Modules\Billing\Actions\GenerateInvoices;
use App\Modules\Billing\Actions\VoidInvoice;
use App\Modules\Billing\Actions\WaiveLateFee;
use App\Modules\Billing\Models\ChargeTemplate;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\InvoiceLine;
use App\Modules\Payments\Actions\RecordOfflinePayment;
use App\Modules\Payments\Actions\ReversePayment;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\TenantPaymentEvent;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Actions\EndLease;
use App\Modules\Tenancy\Actions\UpdateLateFee;
use App\Modules\Tenancy\Data\LateFeeSettings;
use App\Modules\Tenancy\Enums\LateFeeType;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Concerns\AssertsLedgerInvariants;
use Tests\Concerns\CreatesLandlords;
use Tests\TestCase;

class LedgerInvariantTest extends TestCase
{
    use AssertsLedgerInvariants, CreatesLandlords, RefreshDatabase;

    /** Own seeded generator: the global mt_rand stream is shared with factories, so it varies with test order. */
    private Randomizer $rng;

    /**
     * @return array<string, array{int}>
     */
    public static function seeds(): array
    {
        return ['seed 20261209' => [20261209], 'seed 7' => [7], 'seed 424242' => [424242]];
    }

    /**
     * If a coverage count at the end fails for a seed, change the seed. Never weaken the invariant assertions.
     */
    #[DataProvider('seeds')]
    public function test_random_operations_keep_the_ledger_and_invoices_consistent(int $seed): void
    {
        Exceptions::fake();
        $this->rng = new Randomizer(new Mt19937($seed));
        $start = CarbonImmutable::parse('2027-01-01 09:00:00', 'Africa/Lagos');
        $this->travelTo($start);

        $landlord = $this->createLandlord();
        $landlord->forceFill(['invoice_lead_days' => 7])->save();
        $owner = $landlord->owner;
        $lease = Lease::factory()->for(Unit::factory()->for(Property::factory()->for($landlord)))->create([
            'starts_on' => '2027-01-01',
            'ends_on' => '2027-12-31',
            'period' => LeasePeriod::Monthly,
            'rent' => Money::of(10_000_000, 'NGN'),
        ]);
        ChargeTemplate::newFor($lease, 'Service', Money::of(750_000, 'NGN'));
        // A recurring fee from day one so late fees and waivers happen often; changed at random below.
        app(UpdateLateFee::class)->handle($lease, new LateFeeSettings(LateFeeType::Flat, 500_000, 3, true));
        $reversals = 0;
        $waivers = 0;
        $settingsChanges = 0;
        $keys = [];

        // 240 days so a last day can pass and the daily sync ends the lease mid-run; arrears keep accruing after.
        for ($day = 0; $day < 240; $day++) {
            $today = $start->addDays($day);
            $this->travelTo($today);
            $date = CarbonImmutable::parse($today->toDateString());

            // The daily jobs, in production order: statuses 00:05, invoices 00:10, overdue and late fees 00:15.
            // A job swallows per-lease failures (report + exit 1), so assert the exit code to see them here.
            $this->assertSame(0, Artisan::call('leases:sync-statuses'), Artisan::output());
            app(GenerateInvoices::class)->handle($lease);
            $this->assertSame(0, Artisan::call('invoices:mark-overdue'), Artisan::output());

            $roll = $this->rng->getInt(1, 14);

            if ($roll <= 2) {
                // One in four submissions replays an earlier form (double click / retry): no second write.
                $replay = $keys !== [] && $this->rng->getInt(1, 4) === 1;
                $key = $replay ? $keys[$this->rng->getInt(0, count($keys) - 1)] : (string) Str::uuid();
                $before = Payment::count();
                app(RecordOfflinePayment::class)->handle(
                    $lease,
                    Money::of($this->rng->getInt(1, 1_200) * 10_000, 'NGN'),
                    $date->subDays($this->rng->getInt(0, 20)),
                    null,
                    null,
                    $owner,
                    $key,
                );
                $this->assertSame($replay ? $before : $before + 1, Payment::count());
                $keys[] = $key;
            } elseif ($roll === 3) {
                $reversals += $this->reverseRandomPayment($owner);
            } elseif ($roll === 4) {
                app(CreateOneOffCharge::class)->handle($lease, 'Repair', Money::of($this->rng->getInt(1, 500) * 10_000, 'NGN'), $date->addDays($this->rng->getInt(0, 30)));
            } elseif ($roll === 5) {
                $this->voidRandomUnpaidInvoice($owner);
            } elseif ($roll === 6) {
                // Set or move the last day (today or later) while still active; once the sync has ended the lease
                // it is final. Billing follows the last day from the next generation.
                $lastDay = $date->addDays($this->rng->getInt(0, 200));
                $endsOn = $lease->ends_on->toDateString();
                $current = $lease->fresh() ?? $lease;

                if ($current->status === LeaseStatus::Active) {
                    app(EndLease::class)->handle($current, $lastDay->toDateString() > $endsOn ? CarbonImmutable::parse($endsOn) : $lastDay);
                }
            } elseif ($roll === 7) {
                app(UpdateLateFee::class)->handle($lease, $this->randomLateFee());
                $settingsChanges++;
            } elseif ($roll === 8) {
                $waivers += $this->waiveRandomLateFee($owner);
            }

            $this->assertLeaseLedgerMatchesInvoices($lease);
        }

        $this->assertGreaterThan(4, Invoice::query()->where('kind', 'period')->count());
        $this->assertGreaterThan(4, Payment::count());
        $this->assertGreaterThan(0, $reversals);
        $this->assertGreaterThan(0, $settingsChanges);
        $this->assertGreaterThan(0, InvoiceLine::query()->where('type', 'late_fee')->count());
        $this->assertGreaterThan(0, $waivers);
        $this->assertGreaterThan(0, TenantPaymentEvent::query()->where('kind', 'overdue')->count());

        // Unwind everything: reverse every payment, then void every invoice (now all unpaid). The receivable
        // must return to exactly zero, no payment event may stay live, and every invariant must still hold.
        foreach (Payment::query()->where('status', 'succeeded')->orderBy('id')->get() as $payment) {
            app(ReversePayment::class)->handle($payment, 'Unwind', $owner);
        }
        foreach (Invoice::query()->where('status', '!=', 'void')->orderBy('id')->get() as $invoice) {
            app(VoidInvoice::class)->handle($invoice, $owner);
        }

        $this->assertTrue(app(LeaseAccounts::class)->receivableBalance($lease)->isZero());
        $this->assertSame(0, TenantPaymentEvent::query()->whereNotNull('payment_id')->whereNull('reversed_at')->count());
        $this->assertLeaseLedgerMatchesInvoices($lease);
        Exceptions::assertNothingReported();
    }

    private function reverseRandomPayment(User $owner): int
    {
        $payments = Payment::query()->where('status', 'succeeded')->orderBy('id')->get();

        if ($payments->isEmpty()) {
            return 0;
        }

        app(ReversePayment::class)->handle($payments[$this->rng->getInt(0, $payments->count() - 1)], 'Scenario', $owner);

        return 1;
    }

    private function voidRandomUnpaidInvoice(User $owner): void
    {
        $invoices = Invoice::query()->whereIn('status', ['open', 'overdue'])->where('paid_amount', 0)->orderBy('id')->get();

        if ($invoices->isNotEmpty()) {
            app(VoidInvoice::class)->handle($invoices[$this->rng->getInt(0, $invoices->count() - 1)], $owner);
        }
    }

    private function randomLateFee(): LateFeeSettings
    {
        $grace = $this->rng->getInt(0, 10);
        $recurring = $this->rng->getInt(0, 1) === 1;

        return match ($this->rng->getInt(0, 2)) {
            0 => LateFeeSettings::none(),
            1 => new LateFeeSettings(LateFeeType::Flat, $this->rng->getInt(1, 1_000) * 1_000, $grace, $recurring),
            default => new LateFeeSettings(LateFeeType::Percent, $this->rng->getInt(1, 2_000), $grace, $recurring),
        };
    }

    private function waiveRandomLateFee(User $owner): int
    {
        $lines = InvoiceLine::query()
            ->select('invoice_lines.*')
            ->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')
            ->where('invoice_lines.type', 'late_fee')
            ->whereNull('invoice_lines.waived_at')
            ->where('invoice_lines.paid_amount', 0)
            ->where('invoices.status', '!=', 'void')
            ->orderBy('invoice_lines.id')
            ->get();

        if ($lines->isEmpty()) {
            return 0;
        }

        app(WaiveLateFee::class)->handle($lines[$this->rng->getInt(0, $lines->count() - 1)], $owner);

        return 1;
    }
}
```

- [ ] **Step 3: Route inventory**

In `tests/Feature/RouteInventoryTest.php` add:

```php
    public function test_phase_3b_routes_exist_with_their_guards(): void
    {
        $landlordStack = ['auth', 'phone.verified', 'active.role:landlord,manager', 'landlord.context'];

        foreach (['leases.late-fee.update' => 'PUT', 'invoice-lines.waive' => 'POST'] as $name => $method) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, "Route [{$name}] is missing");
            $this->assertContains($method, $route->methods(), "{$name} should accept {$method}");

            foreach ($landlordStack as $required) {
                $this->assertContains($required, $route->gatherMiddleware(), "{$name} is missing {$required}");
            }
        }
    }
```

- [ ] **Step 4: Run it**

Run: `php artisan test --env=testing tests/Feature/Payments/LedgerInvariantTest.php tests/Feature/RouteInventoryTest.php tests/Feature/ModuleBoundaryTest.php`
Expected: PASS for all three seeds. A failure in the invariant suite is a real bug in Tasks 1 to 5: debug it with superpowers:systematic-debugging (print the day, roll and the failing assertion message), fix the production code, keep the test. Only a coverage count (the `assertGreaterThan` lines) may be fixed by changing that seed.

- [ ] **Step 5: Final verification**

```bash
php artisan test --env=testing
vendor/bin/phpstan analyse --memory-limit=1G
vendor/bin/pint --test
php artisan wayfinder:generate --with-form
npx tsc --noEmit
npx vp check resources/js
npm run build
php artisan migrate --pretend
grep -rn "$(printf '\xe2\x80\x94')" app resources/js tests docs/superpowers/plans/2026-12-08-03b-overdue-collections.md
```

Expected: all tests PASS; Larastan clean; Pint reports nothing; no TS or lint errors; build succeeds; `migrate --pretend` lists only `2026_12_09_000001` to `2026_12_09_000003` as pending on a local database at Phase 3a state; the em dash grep prints nothing.

- [ ] **Step 6: Manual smoke (local)**

```bash
php artisan migrate
php artisan invoices:generate
php artisan invoices:mark-overdue
```

Then in the browser as a landlord: create a backdated monthly lease billed from its start with a ₦5,000 late fee, 3 grace days, repeating (the first invoice shows "Overdue"); run `php artisan invoices:mark-overdue` and see the late-fee line; waive it (struck through, "Waived"); change the late fee to 5% on the lease page; record a part payment and see the invoice stay "Overdue" with its paid amount; reverse it; open the tenant page and check Payment history; open the dashboard and check expected vs collected and the overdue list link. As a manager without `payments.view`: no Collections section, no Payment history. As the linked tenant: the lease page shows the overdue badge, the late-fee line and the late-fee sentence.

- [ ] **Step 7: Commit**

```bash
git add tests/Concerns/AssertsLedgerInvariants.php tests/Feature/Payments/LedgerInvariantTest.php tests/Feature/RouteInventoryTest.php
git commit -m "test(ledger): invariants cover late fees, waivers, overdue and payment events"
```

---

## Self-review notes

- Spec coverage: 4 cross-cutting (overdue status, tenant payment events), 5.7 (allocation order with late fees after dues; overdue counts as open; waived lines skipped), 5.8 (daily job, `overdue` status, `tenant_payment_events`, optional per-lease late fee: flat or percent, grace days, once or recurring per period, applied as an invoice line, posted to the ledger), 8 Dashboard (expected vs collected for month and year, overdue list, vacant units via `LandlordOverview`), 10 (idempotent job, ledger balance == displayed balance with late fees and waivers, policy and scope tests). Reminders (5.8 last bullet) are Phase 6.
- 3a "Deferred to 3b" closed: overdue status + daily job + events; late-fee columns and lines (allocation rank existed); collections dashboard. `phase-2a-deferred.md` "late-fee columns on leases" closed.
- Decisions 1 to 8 each live in named classes: `InvoiceStatus::for/unpaidValues` (1), `LateFeeSettings`/`LateFeeRules`/`LeasePolicy::manageLateFee` (2), `LateFeeRule` (3, 4), `ProcessOverdueInvoices` (5), `WaiveLateFee`/`InvoicePolicy::waiveLateFee` (6), `PaymentHistory` (7), `CollectionsOverview` (8).
- Changed from the brief, with reasons: waiving is refused when the fee line itself has money applied (stricter than "invoice paid_amount <= new total" and implies it; needs no allocation surgery). Overdue events are written for every overdue invoice the nightly run sees (not only newly marked ones) so invoices issued already overdue get one too; the partial unique index keeps it to one. Setting a late fee while creating a lease needs `charges.manage`, same as editing it.
- Review fixes: no fee of any type once only late fees are unpaid (I1, `LateFeeRule::amount`); the invariant suite asserts job exit codes and that nothing was reported (I2); an on_time completion clears the invoice's live overdue event (I3); `IssueInvoice` takes the caller's `$today` (M2); waive audit `before` is derived from the locked values (M3); owners setting a late fee at creation are audited (M4); event renamed `OverdueInvoicesFound` because it carries every overdue invoice, not only new ones (M11). M8 rejected (see Known accepted risks).
- Existing 3a tests changed only where the one status rule turns a past-due unpaid invoice into `overdue` (Task 1 Step 5) and in the invariant helpers (Tasks 1 and 9).
- Names used across tasks: `InvoiceStatus::{Overdue,for,unpaidValues,isUnpaid}`, `Invoice::{refreshStatus,syncPaid,scopeVisibleTo}`, `InvoiceLine::{late_fee_seq,waived_at,waived_by_user_id,isWaived}`, `LateFeeType`, `LateFeeSettings::{none,fromLease,fromInput,percentToBps,bpsToPercent,isOn,equals,toAttributes,toAudit,toProps}`, `Lease::lateFee()`, `UpdateLateFee`, `LateFeeRule::{stepsDue,amount}`, `AddLateFee`, `ProcessOverdueInvoices`, `OverdueInvoicesFound(leaseId, invoiceIds, today)`, `WaiveLateFee`, `PaymentEventKind`, `TenantPaymentEvent`, `PaymentHistory::{recordAllocation,recordOverdue,reverse}`, `RecordOverdueEvents`, `TenantPaymentHistory` (contract) / `TenantPaymentHistoryQuery` / `NoPaymentHistory`, `CollectionsOverview`, routes `leases.late-fee.update`, `invoice-lines.waive`, command `invoices:mark-overdue`, audit actions `lease.late_fee_changed`, `invoice.late_fee_applied`, `invoice.late_fee_waived`.
- Migrations `2026_12_09_000001` (leases), `000002` (invoice_lines + unpaid index), `000003` (tenant_payment_events); none of the 3a migrations is edited.
