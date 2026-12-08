# Phase 3a: Ledger, Billing and Offline Payments Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Every lease gets a double-entry receivable, rent and dues invoices are issued automatically per lease period, landlords and permitted managers add one-off charges, record and reverse offline payments that are allocated oldest-first, and tenants see their balance, invoices and payments.

**Architecture:** Three new modules. `Ledger` (no dependency on any other module) owns accounts, append-only journals/entries, `PostJournal` and `Balances`. `Billing` (may import `Tenancy`, `Ledger`) owns charge templates, invoices, the period schedule, `GenerateInvoices` (daily command + on lease creation via a `Tenancy` event) and voiding. `Payments` (may import `Billing`, `Ledger`, `Tenancy`) owns offline payments, allocation, the lease account page, the payments list/CSV and the tenant lease page. Cross-module triggers use events: `Tenancy\Events\LeaseCreated` -> Billing generates invoices; `Billing\Events\InvoicesIssued` -> Payments allocates credit.

**Tech Stack:** Laravel 13, PHP 8.4, Postgres 17, Inertia 3 + React 19 + TypeScript, Wayfinder, shadcn/ui, PHPUnit 12, Larastan level 7, Pint, vite-plus (oxlint/oxfmt).

Spec: `docs/superpowers/specs/2026-12-07-mvp-core-collections-design.md` (sections 3, 4 Billing/Payments/Ledger, 5.4, 5.6, 5.7, 10). Previous plan: `docs/superpowers/plans/2026-12-08-02b-managers-invites.md`. Deferred items picked up: `docs/superpowers/plans/phase-2a-deferred.md` (early-ended leases + overlap fix, money input cap, `toDecimalString(PHP_INT_MIN)`).

## Decisions pending Margaret

Implemented now as described; each is isolated so a different answer changes one class. Do not merge to production before sign-off.

1. **Lease termination semantics.** `EndLease` records `terminated_on` = the tenant's last day (default today, clamped into the lease term; must be within `starts_on..ends_on`). Only active leases can be ended; upcoming leases are cancelled instead (decision 7). A last day of today or later keeps the lease `active`; `leases:sync-statuses` ends it once today > last day, and unit occupancy follows the status. While the lease is still active the last day can be changed (new date >= today, within the term) or cleared ("Undo end"), audited as `lease.last_day_changed`; the overlap check applies to the new date. Already-issued invoices are untouched (no auto-void, no refund, no proration), including ones past a last day moved earlier; the landlord voids manually. Isolated in `EndLease`, `SyncLeaseStatuses`, `LeaseSchedule::periods()`, `CreateLease` overlap query.
2. **Last-day boundary is inclusive.** `terminated_on` is the last occupied day, like `ends_on`. Billing skips periods with `period_start > coalesce(terminated_on, ends_on)`, so a period that starts on the last day IS billed in full (one day, full rent, no proration). The overlap check uses the same inclusive date.
3. **No proration.** Every period invoice carries the full rent, including a short final period (lease ends mid-period) and every billed period. Isolated in `GenerateInvoices`.
4. **Dues bill once per lease period** at the template amount, on the same invoice as rent. No independent dues frequency in MVP (spec 4 mentions "own frequency"). Isolated in `GenerateInvoices`.
5. **Offline overpayment becomes tenant credit.** Unallocated money stays on the payment, the receivable goes negative, and credit is applied automatically to the next invoice issued (and any open invoice). Online overpayment rules arrive with Phase 4.
6. **Voiding is a write-off rule.** The owner, or a manager with `charges.manage` (+ `tenants.view`, in scope), may void an invoice only while `paid_amount = 0`. A voided period invoice is never re-issued for that period (the unique key includes void rows); re-billing needs a one-off charge. Isolated in `InvoicePolicy::voidInvoice`, `VoidInvoice`, the `invoices_one_per_lease_period` index.
7. **Cancel a mistaken lease.** The owner, or a manager with `leases.manage` AND `charges.manage` (+ `tenants.view`, in scope; cancelling voids invoices, so it needs the void power of decision 6), may cancel a lease only while it has no succeeded payments and it is upcoming, still in its first rent period (today <= first `period_end`), or was added in the last 7 days (today <= the Lagos date of `created_at` + 7 days). The 7-day grace lets a backdated lease entered by mistake be undone; requiring no succeeded payments keeps cancel from writing off arrears. Eligibility lives in `CancelLease::refusal()`, used by the action (under the lease lock) and the `can.cancel` prop. A cancelled lease accepts no payments, charges or dues. Cancelling sets status `ended`, `terminated_on = starts_on - 1 day` (a zero-length lease, excluded from overlap and billing) and voids every unpaid invoice through the normal void journal, in one transaction, audited as `lease.cancelled`. A new lease with the same start can then be created. Isolated in `Payments\Actions\CancelLease`.
8. **Billing start for existing leases (backfill).** Migration `000010` sets `billing_starts_on` for leases that exist before 3a: active leases bill from the next period start after today (Lagos), because rent is paid in advance (`due_on = period_start`) and the current period is already due and usually already paid outside Ibudo; upcoming and ended leases keep `starts_on` (ended leases are never billed by the daily job anyway). No production data exists yet; the rule stays for any environment with data.
9. **Billing start choices on lease creation.** `lease_start` (bill every period), `current_period` (bill from the period containing today) or `next_period` (the tenant has paid for the current period). A backdated lease's current period must be explicitly billed or skipped: for leases that already started there is no preselected option and the server requires a choice. Upcoming leases only allow `lease_start` (the choice is hidden).

## Global Constraints

- Module boundaries (enforced by `tests/Feature/ModuleBoundaryTest.php`): `Ledger` imports no other module (`Identity`, `Portfolio`, `Tenancy`, `Billing`, `Payments`, `Admin`); `Billing` must not import `Payments`; `Identity`, `Portfolio`, `Tenancy` import none of `Ledger`, `Billing`, `Payments`. `Billing` and `Payments` may use `Portfolio\Access\*`, `Portfolio\Enums\LandlordPermission`, Portfolio models, `Admin\Audit\AuditLogger` and `App\Models\User` (upstream infrastructure, same as `Tenancy`). Never mention a forbidden namespace even in comments (the test is a string search).
- Money: integer kobo + ISO currency via `App\Support\Money`; never floats. Every user-typed amount goes through `App\Support\Rules\MoneyAmount` (validation) and `Money::fromDecimal()` (parsing); both cap input at ₦999,999,999,999.99 (`Money::MAX_INPUT_AMOUNT = 99_999_999_999_999`). Amounts must be > 0.
- Money columns are `bigInteger` with Postgres `CHECK` constraints (`> 0`, `paid_amount` within `0..total`); denormalized `paid_amount` always equals the sum of its parts.
- Ledger is append-only: `journals` and `ledger_entries` reject `UPDATE`/`DELETE` via a Postgres trigger (`ledger_reject_change()`) AND model `updating`/`deleting` events throwing `LogicException`. Corrections are reversing journals. Every journal has >= 2 lines, one currency, positive amounts and debits == credits, else `UnbalancedJournalException` and nothing is written.
- Ledger accounts: `tenant_receivable` per lease (`owner_type = 'lease'`), `landlord_payable` per landlord (`owner_type = 'landlord'`), via `Billing\Accounting\LeaseAccounts`. Issue: Dr receivable / Cr payable. Offline payment: Dr payable / Cr receivable. Void and reversal post the mirror journal.
- Dates: "today" is `BusinessDate::today()` (`Africa/Lagos`). Date-cast attributes are UTC midnight while `BusinessDate::today()` is Lagos midnight, so compare dates with `->toDateString()` strings, never Carbon instant comparisons across the two.
- Periods: period k starts at `starts_on->addMonthsNoOverflow(k * months)` (annual 12, biannual 6, quarterly 3, monthly 1), always computed from `starts_on` (no drift); `period_end = min(next start - 1 day, ends_on)`; `due_on = period_start`; issued when `period_start - landlord.invoice_lead_days <= today`; skipped when `period_start < billing_starts_on`; never issued when `period_start > coalesce(terminated_on, ends_on)` (inclusive last day). Leases are `active` until today > last day.
- Idempotency: one period invoice per `(lease_id, period_start)` (partial unique index `WHERE kind = 'period'`, void invoices included so a voided period is never re-billed); `GenerateInvoices` and `AllocateLeasePayments` lock the lease row (`lockForUpdate`) and are safe to run repeatedly. User-submitted money writes (`payments.store`, one-off `invoices.store`) require a hidden `idempotency_key` (UUID from `crypto.randomUUID()`, regenerated each time the dialog opens), stored with unique indexes `payments (landlord_id, idempotency_key)` and `invoices (landlord_id, idempotency_key)`; a repeated key returns the existing record with no second write, audit or toast "already recorded"; a key already used for a different lease (stale form or crafted request, including the cross-lease unique-index race) is a validation error on `idempotency_key`.
- Allocation (spec 5.7): unallocated money of `succeeded` payments, oldest `paid_on` then id first, applied to `open`/`partially_paid` invoices by `due_on` then id, within an invoice lines ordered rent, dues, late_fee, one_off, then line id.
- Void: allowed for the owner or a manager with `charges.manage` (plus `tenants.view` and property scope), only when `paid_amount = 0`. A voided period invoice blocks re-issue of that period because the unique key includes void rows. Reverse: only `succeeded` payments, reason required; allocations deleted then allocation re-run.
- Permissions: `charges.manage`, `payments.view`, `payments.record_offline` become assignable; each requires `tenants.view` (server rule + UI auto-check, same as existing dependents). Policies check `tenants.view` AND the action permission AND property scope via `LandlordAccess::allows($user, $landlordId, $permission, $propertyId)`. Owners pass every check.
- Authorization before validation: FormRequests `authorize()` via the policy, and controllers call `Gate::authorize`. Out-of-scope or foreign records return 403 (policy); tenant-side foreign leases return 404.
- Audit: every Billing/Payments write is recorded with `AuditLogger::record($action, $subject, $before, $after, $landlordId)` for owners and managers alike (the row a manager write produces is identical to what `ManagerAudit` writes; owners are audited too because these are money writes, same precedent as tenant invites). Lease writes stay on `ManagerAudit` (`lease.created`, `lease.ended`, `lease.last_day_changed`, `lease.end_undone`). Action names: `charge_template.created|updated|deleted`, `invoice.one_off_created`, `invoice.voided`, `payment.recorded`, `payment.reversed`, `lease.cancelled`.
- Per-row actions on the lease account page come from row policies, not the page-level `can.*` props: each invoice's `can_void` is `Gate::allows('voidInvoice', $invoice)` (plus not void and `paid_amount = 0`) and each payment's `can_reverse` is `Gate::allows('reverse', $payment)` (plus `succeeded`), with the loaded lease set as the row's `lease` relation so the policy does not query per row. Tenant pages and the payments list always pass `false`.
- Billing start (`leases.billing_starts_on`) is always a period boundary computed server-side from the lease-create choice `billing_start` (`App\Modules\Tenancy\Enums\BillingStart`): `lease_start` = `starts_on`; `current_period` = the last period start <= today (Lagos), via `LeasePeriod::currentStart()`; `next_period` ("Tenant has paid for the current period") = the first period start strictly after today, via `LeasePeriod::firstStartAfter()`. Upcoming leases (`starts_on` > today) only allow `lease_start` (validated, and enforced in `CreateLease` with `BillingStartNotAllowedException`; the UI hides the choice and omitting it means `lease_start`). For leases that already started, `billing_start` is required and has no preselected option. Never user-entered as a date. `CreateLease` asserts `LeasePeriod::isPeriodStart()` before saving.
- Ledger references: `Relation::morphMap(['invoice' => Invoice::class])` (Billing) and `['payment' => Payment::class]` (Payments) are registered so append-only `journals.reference_type` never stores class names.
- Stale-tab guard (main, PR #5): `resources/js/hooks/use-landlord-header.ts` adds `X-Landlord-Id` to every non-GET Inertia visit and `ResolveCurrentLandlord::HEADER` redirects to the dashboard with an error toast on mismatch. Every new landlord-context write route in this plan is covered automatically (no per-form work); all writes, including the multipart proof upload, go through Inertia `<Form>`/router so they carry the header. GET downloads (CSV, proof) are safe methods and are not checked. Tests that post without the header still pass (the guard only acts when the header is present).
- Landlord routes use `PortfolioServiceProvider::LANDLORD_MIDDLEWARE`; tenant routes use `TenancyServiceProvider::TENANT_MIDDLEWARE` and are scoped strictly by `tenants.user_id`.
- Proof uploads: optional, `jpg,jpeg,png,pdf`, max 5 MB, stored on the private `local` disk under `payment-proofs/{landlord_id}/`, served only through `payments.proof` (policy `view`). Never exposed to tenants.
- CSV export streams (`response()->streamDownload`), uses the same filters and `Payment::visibleTo()` as the list, and neutralizes formula injection (cells starting with `= + - @ \t \r` are prefixed with `'`). `fputcsv` always gets an explicit `escape: ''` (PHP 8.4 deprecation).
- New migrations: `2026_12_08_000010` .. `2026_12_08_000013`; never edit already-run migrations. Never run `migrate:fresh` without `--env=testing`. Local DB: `php artisan migrate`.
- Frontend: Wayfinder named-route imports from `@/routes/...` (route names avoid JS reserved words: `invoices.mark-void` -> `markVoid`, `payments.csv` -> `csv`), kit components, native `<select>`/`<input type="date">`/`<input type="checkbox">`/`<input type="file">`, `ConfirmAction` for destructive actions, `Inertia::flash('toast', ...)` for feedback, `can.*` props per page. No new npm or composer dependencies.
- Copy: plain English, no em dashes, naira shown via `formatMoney`.
- Commands: tests `php artisan test --env=testing <path>`; Larastan `vendor/bin/phpstan analyse --memory-limit=1G`; Pint `vendor/bin/pint --dirty`; Wayfinder `php artisan wayfinder:generate --with-form`; frontend `npx tsc --noEmit` and `npx vp check <files>` (re-run with `--fix` if it only reports formatting).

## Known accepted risks

- **Full-rent short periods:** a lease ending mid-period gets a full-rent last invoice (pending Margaret, decision 3). Landlord can void.
- **Template edits are forward only:** changing or deleting a dues template never alters issued invoices; `invoice_lines` keep name and amount snapshots (`charge_template_id` is `nullOnDelete`).
- **Allocation is incremental, not recomputed:** existing allocations are kept when new invoices or payments arrive; only reversal releases money. Result equals a full recompute except after reversals, where freed credit flows to the oldest open lines.
- **Invoice generation runs inside the lease-creation transaction:** a billing failure rolls back lease creation (safer than a lease with missing invoices). The daily command logs and skips failing leases.
- **`local` disk has `serve => true`:** Laravel serves files from it only via signed URLs, which this code never generates; proofs are read only through the authorized route.
- **Currency is NGN everywhere in input parsing** (`MoneyAmount` parses as NGN, as `LeaseRequest` already did). Multi-currency input stays deferred.
- **Cancel racing a payment or charge:** the policy refuses writes on a cancelled lease; if a cancel commits between the policy check and the write, the action re-checks under the lease lock and throws `LeaseCancelledException`, which the payment and one-off charge controllers map to a `lease` form error ("This lease was cancelled."); nothing is written.
- **Save + audit not in one transaction** (same as 2b, Phase 8 item): money writes commit, then the audit row is inserted.

## Deferred to 3b

- `overdue` invoice status, daily overdue job and `tenant_payment_events` (spec 5.8, 4 cross-cutting).
- Late fees: lease `late_fee_type`, `late_fee_value`, `late_fee_grace_days`, `late_fee_recurring` columns, late-fee lines (the `late_fee` line type and allocation rank exist already). Blocked on Margaret (defaults).
- Collections dashboard numbers (expected vs collected, overdue list).
- Reminders (Phase 6), receipts PDF (Phase 4), online payments and provider columns on `payments` (Phase 4, own migration), `cash_offline` / fee accounts usage (Phase 4).
- Date/period sanity limits on leases (year bounds, period longer than the lease) stay deferred; `LeaseSchedule` caps a lease at 1200 periods defensively.

---

## File Structure

```
app/Support/
  Money.php                                  (modify) input cap, toDecimalString(PHP_INT_MIN)
  Rules/MoneyAmount.php                      shared validation rule for typed amounts
  IdempotencyKeyConflict.php                 key reused for a different lease (Payments and Billing)
app/Modules/Ledger/
  Enums/{AccountKind,EntryDirection}.php
  Models/{LedgerAccount,Journal,LedgerEntry}.php
  Posting/{JournalLine,PostJournal}.php
  Accounts/LedgerAccounts.php                resolve-or-create account by owner/kind/currency
  Queries/Balances.php                       debit-minus-credit balances
  Exceptions/UnbalancedJournalException.php
app/Modules/Tenancy/
  Enums/LeasePeriod.php                      (modify) months(), firstStartAfter(), isPeriodStart()
  Enums/BillingStart.php                     lease_start | current_period | next_period
  Events/LeaseCreated.php
  Models/Lease.php                           (modify) terminated_on, billing_starts_on, clampToTerm(), lastDay()
  Actions/{CreateLease,EndLease}.php         (modify) billing start, termination date, overlap fix, event
  Exceptions/{BillingStartNotAllowedException,PeriodOutOfRangeException}.php
  Queries/LandlordOverview.php, Http/Controllers/MyHomesController.php   (modify) use the last day
  Console/SyncLeaseStatuses.php              (modify) ends leases once today > last day
  Http/Requests/{LeaseRequest,EndLeaseRequest}.php
  Http/Controllers/{LeaseController,TenantController}.php   (modify)
  Policies/LeasePolicy.php                   (modify) view(), cancel()
  Queries/LeaseUnitOccupancy.php             (modify) activeLeaseIds()
app/Modules/Portfolio/
  Enums/LandlordPermission.php               (modify) assignable + needsTenantsView()
  Http/Requests/ManagerAccessRequest.php     (modify) dependency rule uses needsTenantsView()
  Contracts/UnitOccupancy.php                (modify) activeLeaseIds()
  Http/Controllers/PropertyController.php    (modify) unit rows carry lease_id
app/Modules/Billing/
  BillingServiceProvider.php, routes.php
  Enums/{InvoiceKind,InvoiceStatus,InvoiceLineType}.php
  Models/{ChargeTemplate,Invoice,InvoiceLine}.php
  Data/InvoiceLineData.php                   typed invoice line input
  Schedule/{BillingPeriod,LeaseSchedule}.php
  Accounting/LeaseAccounts.php               lease receivable / landlord payable accounts
  Actions/{IssueInvoice,GenerateInvoices,CreateOneOffCharge,VoidInvoice}.php
  Events/InvoicesIssued.php
  Listeners/GenerateInvoicesForNewLease.php
  Console/GenerateInvoicesCommand.php
  Exceptions/InvoiceNotVoidableException.php
  Policies/{LeaseCharges,InvoicePolicy,ChargeTemplatePolicy}.php
  Http/Controllers/{ChargeTemplateController,InvoiceController}.php
  Http/Requests/{ChargeTemplateRequest,OneOffChargeRequest}.php
app/Modules/Payments/
  PaymentsServiceProvider.php, routes.php, routes-tenant.php
  Enums/{PaymentMethod,PaymentStatus}.php
  Models/{Payment,PaymentAllocation}.php
  Allocation/AllocateLeasePayments.php
  Actions/{RecordOfflinePayment,ReversePayment,CancelLease}.php
  Listeners/AllocateAfterInvoicesIssued.php
  Exceptions/{PaymentNotReversibleException,LeaseNotCancellableException}.php
  Queries/{LeaseAccountSummary,PaymentFilters}.php
  Presenters/AccountRows.php                 array shapes shared by landlord and tenant pages
  Support/CsvCell.php                        formula-injection guard
  Policies/PaymentPolicy.php
  Http/Controllers/{LeaseAccountController,LeaseCancellationController,PaymentController,PaymentListController,TenantLeaseController}.php
  Http/Requests/{RecordPaymentRequest,ReversePaymentRequest}.php
bootstrap/providers.php                      (modify) Billing, Payments providers
routes/console.php                           (modify) invoices:generate 00:10 Lagos
database/migrations/2026_12_08_000010_add_billing_dates_to_leases_table.php
database/migrations/2026_12_08_000011_create_ledger_tables.php
database/migrations/2026_12_08_000012_create_billing_tables.php
database/migrations/2026_12_08_000013_create_payments_tables.php
database/factories/LeaseFactory.php          (modify) billing_starts_on
resources/js/types/{billing,portfolio,index}.ts
resources/js/lib/billing.ts
resources/js/components/confirm-action.tsx   (modify) optional children (extra fields)
resources/js/components/manager-access-fields.tsx  (modify) new dependents
resources/js/components/app-sidebar.tsx      (modify) Payments item
resources/js/components/billing/{account-summary,invoice-list,payment-list,record-payment-dialog,one-off-charge-dialog,charge-templates}.tsx
resources/js/pages/leases/{create,show}.tsx  (create.tsx modify)
resources/js/pages/payments/index.tsx
resources/js/pages/tenant/{homes,lease}.tsx  (homes.tsx modify)
resources/js/pages/{tenants,properties}/show.tsx   (modify) end-lease date, links to lease page
tests/Concerns/AssertsLedgerInvariants.php
tests/Unit/Support/MoneyTest.php             (modify)
tests/Feature/Support/MoneyAmountRuleTest.php
tests/Feature/Ledger/PostJournalTest.php
tests/Feature/Tenancy/{LeaseTerminationTest,BillingStartBackfillTest,LeaseTest,ManagerTenancyAccessTest,SyncLeaseStatusesTest}.php
tests/Feature/Billing/{LeaseScheduleTest,GenerateInvoicesTest,OneOffAndVoidTest,BillingPolicyTest,ChargeTemplateHttpTest,InvoiceHttpTest}.php
tests/Feature/Payments/{AllocationTest,PaymentPolicyTest,PaymentHttpTest,LeaseAccountPageTest,PaymentListTest,TenantLeasePageTest,CancelLeaseTest,LedgerInvariantTest}.php
tests/Feature/Portfolio/ManagerManagementTest.php  (modify) payments.view now assignable
tests/Feature/{ModuleBoundaryTest,RouteInventoryTest}.php   (modify)
```

## Task overview and model tier

| # | Task | Suggested model |
|---|---|---|
| 1 | Money input cap, `MoneyAmount` rule | cheap (code complete) |
| 2 | Ledger module | standard |
| 3 | Lease last day, `billing_starts_on` + backfill, overlap fix, `LeaseCreated` | standard |
| 4 | Billing core: schedule, invoices, generation, command | strongest (money logic) |
| 5 | Payments core: offline payments, allocation, reversal | strongest (money logic) |
| 6 | One-off charges and voiding | standard |
| 7 | Permissions and policies | standard |
| 8 | Billing HTTP (templates, one-off, void) | cheap |
| 9 | Payments HTTP (record, reverse, proof) | cheap |
| 10 | Lease account page + links | standard (UI) |
| 11 | Payments list, filters, CSV, sidebar | standard |
| 12 | Tenant lease page | cheap |
| 13 | Cancel a mistaken lease | standard |
| 14 | Ledger invariant suite and final verification | standard |

---

### Task 1: Money input cap and the shared `MoneyAmount` rule

**Files:**
- Create: `app/Support/Rules/MoneyAmount.php`, `tests/Feature/Support/MoneyAmountRuleTest.php`
- Modify: `app/Support/Money.php`, `app/Modules/Tenancy/Http/Requests/LeaseRequest.php`, `tests/Unit/Support/MoneyTest.php`
- Test: `tests/Unit/Support/MoneyTest.php`, `tests/Feature/Support/MoneyAmountRuleTest.php`, `tests/Feature/Tenancy/LeaseTest.php` (unchanged, must stay green)

**Interfaces:**
- Consumes: `Money::fromDecimal()`.
- Produces:
  - `Money::MAX_INPUT_INTEGER_DIGITS = 12`, `Money::MAX_INPUT_AMOUNT = 99_999_999_999_999`; `Money::fromDecimal()` rejects more than 12 integer digits.
  - `Money::toDecimalString()` safe for `PHP_INT_MIN`.
  - `new App\Support\Rules\MoneyAmount(string $label = 'Amount')`: validation rule. Messages: `Enter an amount in naira, e.g. 1,200,000 or 1200000.50.`, `{label} cannot be more than ₦999,999,999,999.99.`, `{label} must be more than zero.`

Why the cap lives in `fromDecimal` (and the rule only explains it): every typed amount is parsed there, so no controller can forget the cap; 99,999,999,999,999 kobo is far below JS `2^53` and `percentageBps` overflow.

- [ ] **Step 1: Write the failing tests**

In `tests/Unit/Support/MoneyTest.php` replace `test_from_decimal_parses_naira_strings`, `test_from_decimal_rejects_bad_input` and add `test_to_decimal_string_handles_int_min`:

```php
    public function test_from_decimal_parses_naira_strings(): void
    {
        $this->assertSame(120000000, Money::fromDecimal('1200000', 'NGN')->amount);
        $this->assertSame(120000050, Money::fromDecimal('1,200,000.5', 'NGN')->amount);
        $this->assertSame(9905, Money::fromDecimal(' 99.05 ', 'NGN')->amount);
        $this->assertSame('NGN', Money::fromDecimal('1', 'NGN')->currency);
        $this->assertSame(123400, Money::fromDecimal('1,234', 'NGN')->amount);
        $this->assertSame(Money::MAX_INPUT_AMOUNT, Money::fromDecimal('999,999,999,999.99', 'NGN')->amount);
        $this->assertSame(Money::MAX_INPUT_AMOUNT, Money::fromDecimal('999999999999.99', 'NGN')->amount);
        $this->assertSame(1234500, Money::fromDecimal('12345', 'NGN')->amount);
    }

    public function test_from_decimal_rejects_bad_input(): void
    {
        $bad = [
            '', 'abc', '1.234', '-5', '1e5', '12.', '1,5', '1,2,3', '1 000', '12,34.00', '.5', '1234567890123456',
            '1,000,000,000,000', '1000000000000', '999,999,999,999,999',
        ];

        foreach ($bad as $value) {
            try {
                Money::fromDecimal($value, 'NGN');
                $this->fail("Accepted [{$value}]");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_to_decimal_string_handles_int_min(): void
    {
        $this->assertSame('-92233720368547758.08', Money::of(PHP_INT_MIN, 'NGN')->toDecimalString());
        $this->assertSame('-0.05', Money::of(-5, 'NGN')->toDecimalString());
        $this->assertSame('0.00', Money::of(0, 'NGN')->toDecimalString());
    }
```

Create `tests/Feature/Support/MoneyAmountRuleTest.php`:

```php
<?php

namespace Tests\Feature\Support;

use App\Support\Rules\MoneyAmount;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class MoneyAmountRuleTest extends TestCase
{
    private function errorFor(mixed $value, string $label = 'Amount'): ?string
    {
        $validator = Validator::make(['amount' => $value], ['amount' => [new MoneyAmount($label)]]);

        return $validator->errors()->first('amount') ?: null;
    }

    public function test_accepts_valid_amounts(): void
    {
        $this->assertNull($this->errorFor('1,200,000'));
        $this->assertNull($this->errorFor('0.01'));
        $this->assertNull($this->errorFor('999,999,999,999.99'));
    }

    public function test_rejects_bad_format_zero_and_too_large(): void
    {
        $this->assertSame('Enter an amount in naira, e.g. 1,200,000 or 1200000.50.', $this->errorFor('abc'));
        $this->assertSame('Enter an amount in naira, e.g. 1,200,000 or 1200000.50.', $this->errorFor(['1']));
        $this->assertSame('Rent must be more than zero.', $this->errorFor('0', 'Rent'));
        $this->assertSame('Amount cannot be more than ₦999,999,999,999.99.', $this->errorFor('1,000,000,000,000'));
        $this->assertSame('Amount cannot be more than ₦999,999,999,999.99.', $this->errorFor('1000000000000.50'));
    }
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test --env=testing tests/Unit/Support/MoneyTest.php tests/Feature/Support/MoneyAmountRuleTest.php`
Expected: FAIL (`Undefined constant Money::MAX_INPUT_AMOUNT`, class `MoneyAmount` not found, `999,999,999,999,999` accepted).

- [ ] **Step 3: Implement**

In `app/Support/Money.php` add the constants at the top of the class body:

```php
    /** Most integer naira digits a user may type (₦999,999,999,999.99). */
    public const MAX_INPUT_INTEGER_DIGITS = 12;

    /** Largest typed amount in minor units. */
    public const MAX_INPUT_AMOUNT = 99_999_999_999_999;
```

Replace `fromDecimal()` and `toDecimalString()`:

```php
    /**
     * Parse a user-typed decimal amount for a two-decimal currency (e.g. "1,200,000.50"), capped at
     * MAX_INPUT_AMOUNT so sums stay far below JS 2^53 and int64 overflow.
     */
    public static function fromDecimal(string $value, string $currency): self
    {
        $trimmed = trim($value);

        if (preg_match('/^(\d{1,3}(?:,\d{3})+|\d{1,15})(?:\.(\d{1,2}))?\z/', $trimmed, $matches) !== 1) {
            throw new InvalidArgumentException("Invalid amount [{$value}].");
        }

        $integer = str_replace(',', '', $matches[1]);

        if (strlen($integer) > self::MAX_INPUT_INTEGER_DIGITS) {
            throw new InvalidArgumentException("Amount [{$value}] exceeds the maximum.");
        }

        $minor = ((int) $integer) * 100 + (int) str_pad($matches[2] ?? '', 2, '0');

        return self::of($minor, $currency);
    }

    public function toDecimalString(): string
    {
        // Work on the non-positive side so PHP_INT_MIN never overflows abs().
        $nonPositive = $this->amount < 0 ? $this->amount : -$this->amount;
        $major = ltrim((string) intdiv($nonPositive, 100), '-');
        $minor = str_pad((string) -($nonPositive % 100), 2, '0', STR_PAD_LEFT);

        return ($this->amount < 0 ? '-' : '').($major === '' ? '0' : $major).'.'.$minor;
    }
```

Create `app/Support/Rules/MoneyAmount.php`:

```php
<?php

namespace App\Support\Rules;

use App\Support\Money;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use InvalidArgumentException;

/**
 * A positive naira amount typed by a user, e.g. "1,200,000" or "1200000.50", at most ₦999,999,999,999.99.
 */
final class MoneyAmount implements ValidationRule
{
    public function __construct(private readonly string $label = 'Amount') {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $raw = is_string($value) || is_int($value) ? trim((string) $value) : '';

        try {
            $money = Money::fromDecimal($raw, 'NGN');
        } catch (InvalidArgumentException) {
            $integerDigits = strlen(str_replace(',', '', explode('.', $raw)[0]));
            $wellFormed = preg_match('/^[\d,]+(?:\.\d{1,2})?\z/', $raw) === 1;

            $fail($wellFormed && $integerDigits > Money::MAX_INPUT_INTEGER_DIGITS
                ? "{$this->label} cannot be more than ₦999,999,999,999.99."
                : 'Enter an amount in naira, e.g. 1,200,000 or 1200000.50.');

            return;
        }

        if ($money->amount <= 0) {
            $fail("{$this->label} must be more than zero.");
        }
    }
}
```

In `app/Modules/Tenancy/Http/Requests/LeaseRequest.php` replace the `rent` closure with the rule and drop the now-unused imports (`Money`, `Closure`, `InvalidArgumentException`):

```php
<?php

namespace App\Modules\Tenancy\Http\Requests;

use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Rules\MoneyAmount;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class LeaseRequest extends FormRequest
{
    /**
     * Authorize before validation so unauthorized users never reach the validator.
     */
    public function authorize(): bool
    {
        return Gate::allows('create', Lease::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'unit_id' => ['required', 'integer'],
            'tenant_id' => ['required', 'integer'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['required', 'date_format:Y-m-d', 'after:starts_on'],
            'period' => ['required', Rule::enum(LeasePeriod::class)],
            'rent' => ['required', 'string', new MoneyAmount('Rent')],
        ];
    }
}
```

- [ ] **Step 4: Run tests to verify they pass**

Run: `php artisan test --env=testing tests/Unit/Support/MoneyTest.php tests/Feature/Support/MoneyAmountRuleTest.php tests/Feature/Tenancy`
Expected: PASS.

- [ ] **Step 5: Lint, analyse, commit**

```bash
vendor/bin/pint --dirty
vendor/bin/phpstan analyse --memory-limit=1G
git add app/Support tests/Unit/Support/MoneyTest.php tests/Feature/Support app/Modules/Tenancy/Http/Requests/LeaseRequest.php
git commit -m "feat(money): cap typed amounts at 999,999,999,999.99 and share the MoneyAmount rule"
```

---

### Task 2: Ledger module (accounts, append-only journals, posting, balances)

**Files:**
- Create: `database/migrations/2026_12_08_000011_create_ledger_tables.php`, `app/Modules/Ledger/Enums/AccountKind.php`, `app/Modules/Ledger/Enums/EntryDirection.php`, `app/Modules/Ledger/Models/LedgerAccount.php`, `app/Modules/Ledger/Models/Journal.php`, `app/Modules/Ledger/Models/LedgerEntry.php`, `app/Modules/Ledger/Posting/JournalLine.php`, `app/Modules/Ledger/Posting/PostJournal.php`, `app/Modules/Ledger/Accounts/LedgerAccounts.php`, `app/Modules/Ledger/Queries/Balances.php`, `app/Modules/Ledger/Exceptions/UnbalancedJournalException.php`, `tests/Feature/Ledger/PostJournalTest.php`
- Modify: `tests/Feature/ModuleBoundaryTest.php`
- Test: `tests/Feature/Ledger/PostJournalTest.php`, `tests/Feature/ModuleBoundaryTest.php`

Migration numbered `000011` because Task 3 takes `000010` (lease columns); both are new, order between them does not matter (no cross references).

**Interfaces:**
- Consumes: `Money`.
- Produces:
  - `enum AccountKind: string { TenantReceivable='tenant_receivable'; LandlordPayable='landlord_payable'; PlatformFeeRevenue='platform_fee_revenue'; ProviderFeeExpense='provider_fee_expense'; CashOffline='cash_offline' }`
  - `enum EntryDirection: string { Debit='debit'; Credit='credit' }`
  - Models `LedgerAccount` (`owner_type`, `owner_id`, `kind`, `currency`), `Journal` (`landlord_id`, `description`, `reference_type`, `reference_id`, `posted_at`, `entries()`), `LedgerEntry` (`journal_id`, `ledger_account_id`, `direction`, `amount` int, `currency`, `posted_at`).
  - `JournalLine::debit(LedgerAccount, Money): JournalLine`, `JournalLine::credit(LedgerAccount, Money): JournalLine`
  - `PostJournal::handle(string $description, ?int $landlordId, Model $reference, list<JournalLine> $lines): Journal` (throws `UnbalancedJournalException`)
  - `LedgerAccounts::resolve(string $ownerType, int $ownerId, AccountKind $kind, string $currency): LedgerAccount` (idempotent)
  - `Balances::of(LedgerAccount): Money` and `Balances::ofOwner(string $ownerType, int $ownerId, AccountKind $kind, string $currency): Money`, both debits minus credits (zero when the account does not exist).

Append-only choice: a Postgres trigger is the real guarantee because query-builder `update()`/`delete()` bypass model events; model events add a clear PHP error for Eloquent misuse. Postgres is the only supported database (tests run on it). The function uses `CREATE OR REPLACE` so repeated `migrate:fresh --env=testing` runs (which drop tables but not functions) keep working.

- [ ] **Step 1: Write the failing tests**

Create `tests/Feature/Ledger/PostJournalTest.php`:

```php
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
```

Replace `boundaries()` in `tests/Feature/ModuleBoundaryTest.php`:

```php
    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function boundaries(): array
    {
        $money = ['App\\Modules\\Ledger', 'App\\Modules\\Billing', 'App\\Modules\\Payments'];

        return [
            'Portfolio does not import Tenancy or money modules' => ['Portfolio', ['App\\Modules\\Tenancy', ...$money]],
            'Identity does not import Portfolio, Tenancy or money modules' => ['Identity', ['App\\Modules\\Portfolio', 'App\\Modules\\Tenancy', ...$money]],
            'Tenancy does not import money modules' => ['Tenancy', $money],
            'Ledger imports no other module' => ['Ledger', [
                'App\\Modules\\Identity', 'App\\Modules\\Portfolio', 'App\\Modules\\Tenancy',
                'App\\Modules\\Billing', 'App\\Modules\\Payments', 'App\\Modules\\Admin',
            ]],
        ];
    }
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test --env=testing tests/Feature/Ledger tests/Feature/ModuleBoundaryTest.php`
Expected: FAIL (Ledger classes missing; boundary test errors because `app/Modules/Ledger` does not exist).

- [ ] **Step 3: Write the migration**

Create `database/migrations/2026_12_08_000011_create_ledger_tables.php`:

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
        Schema::create('ledger_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('owner_type', 50);
            $table->unsignedBigInteger('owner_id');
            $table->string('kind', 30);
            $table->char('currency', 3);
            $table->timestamps();

            $table->unique(['owner_type', 'owner_id', 'kind', 'currency']);
        });

        Schema::create('journals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('landlord_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('description');
            $table->string('reference_type', 100)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->timestamp('posted_at');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['reference_type', 'reference_id']);
            $table->index(['landlord_id', 'posted_at']);
        });

        Schema::create('ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('journal_id')->constrained()->restrictOnDelete();
            $table->foreignId('ledger_account_id')->constrained()->restrictOnDelete();
            $table->string('direction', 6);
            $table->bigInteger('amount');
            $table->char('currency', 3);
            $table->timestamp('posted_at');
            $table->timestamp('created_at')->useCurrent();

            $table->index('ledger_account_id');
            $table->index('journal_id');
        });

        DB::statement('ALTER TABLE ledger_entries ADD CONSTRAINT ledger_entries_amount_positive CHECK (amount > 0)');
        DB::statement("ALTER TABLE ledger_entries ADD CONSTRAINT ledger_entries_direction_check CHECK (direction IN ('debit', 'credit'))");

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION ledger_reject_change() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'Ledger rows are append-only (% on %).', TG_OP, TG_TABLE_NAME;
            END;
            $$;
            CREATE TRIGGER journals_append_only BEFORE UPDATE OR DELETE ON journals
                FOR EACH ROW EXECUTE FUNCTION ledger_reject_change();
            CREATE TRIGGER ledger_entries_append_only BEFORE UPDATE OR DELETE ON ledger_entries
                FOR EACH ROW EXECUTE FUNCTION ledger_reject_change();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_entries');
        Schema::dropIfExists('journals');
        Schema::dropIfExists('ledger_accounts');
        DB::unprepared('DROP FUNCTION IF EXISTS ledger_reject_change()');
    }
};
```

- [ ] **Step 4: Write enums, models and exception**

`app/Modules/Ledger/Enums/AccountKind.php`:

```php
<?php

namespace App\Modules\Ledger\Enums;

enum AccountKind: string
{
    case TenantReceivable = 'tenant_receivable';
    case LandlordPayable = 'landlord_payable';
    case PlatformFeeRevenue = 'platform_fee_revenue';
    case ProviderFeeExpense = 'provider_fee_expense';
    case CashOffline = 'cash_offline';
}
```

`app/Modules/Ledger/Enums/EntryDirection.php`:

```php
<?php

namespace App\Modules\Ledger\Enums;

enum EntryDirection: string
{
    case Debit = 'debit';
    case Credit = 'credit';
}
```

`app/Modules/Ledger/Exceptions/UnbalancedJournalException.php`:

```php
<?php

namespace App\Modules\Ledger\Exceptions;

use RuntimeException;

final class UnbalancedJournalException extends RuntimeException {}
```

`app/Modules/Ledger/Models/LedgerAccount.php`:

```php
<?php

namespace App\Modules\Ledger\Models;

use App\Modules\Ledger\Enums\AccountKind;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $owner_type
 * @property int $owner_id
 * @property AccountKind $kind
 * @property string $currency
 */
class LedgerAccount extends Model
{
    protected $fillable = ['owner_type', 'owner_id', 'kind', 'currency'];

    protected function casts(): array
    {
        return [
            'owner_id' => 'integer',
            'kind' => AccountKind::class,
        ];
    }

    /**
     * @return HasMany<LedgerEntry, $this>
     */
    public function entries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class);
    }
}
```

`app/Modules/Ledger/Models/Journal.php`:

```php
<?php

namespace App\Modules\Ledger\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Append-only: the database trigger rejects UPDATE/DELETE; these model guards fail earlier with a clear error.
 *
 * @property int $id
 * @property int|null $landlord_id
 * @property string $description
 * @property string|null $reference_type
 * @property int|null $reference_id
 * @property Carbon $posted_at
 * @property-read Collection<int, LedgerEntry> $entries
 */
class Journal extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'landlord_id' => 'integer',
            'reference_id' => 'integer',
            'posted_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Journals are append-only.'));
        static::deleting(fn () => throw new LogicException('Journals are append-only.'));
    }

    /**
     * @return HasMany<LedgerEntry, $this>
     */
    public function entries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class);
    }
}
```

`app/Modules/Ledger/Models/LedgerEntry.php`:

```php
<?php

namespace App\Modules\Ledger\Models;

use App\Modules\Ledger\Enums\EntryDirection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * @property int $id
 * @property int $journal_id
 * @property int $ledger_account_id
 * @property EntryDirection $direction
 * @property int $amount
 * @property string $currency
 * @property Carbon $posted_at
 */
class LedgerEntry extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'direction' => EntryDirection::class,
            'amount' => 'integer',
            'posted_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Ledger entries are append-only.'));
        static::deleting(fn () => throw new LogicException('Ledger entries are append-only.'));
    }

    /**
     * @return BelongsTo<LedgerAccount, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'ledger_account_id');
    }
}
```

- [ ] **Step 5: Write posting, accounts and balances**

`app/Modules/Ledger/Posting/JournalLine.php`:

```php
<?php

namespace App\Modules\Ledger\Posting;

use App\Modules\Ledger\Enums\EntryDirection;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Support\Money;

final readonly class JournalLine
{
    public function __construct(
        public LedgerAccount $account,
        public EntryDirection $direction,
        public Money $amount,
    ) {}

    public static function debit(LedgerAccount $account, Money $amount): self
    {
        return new self($account, EntryDirection::Debit, $amount);
    }

    public static function credit(LedgerAccount $account, Money $amount): self
    {
        return new self($account, EntryDirection::Credit, $amount);
    }
}
```

`app/Modules/Ledger/Posting/PostJournal.php`:

```php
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
```

`app/Modules/Ledger/Accounts/LedgerAccounts.php`:

```php
<?php

namespace App\Modules\Ledger\Accounts;

use App\Modules\Ledger\Enums\AccountKind;
use App\Modules\Ledger\Models\LedgerAccount;

final class LedgerAccounts
{
    /**
     * The account for an owner/kind/currency, created on first use. Safe under concurrency: the unique index
     * plus firstOrCreate's savepoint-wrapped insert returns the existing row on a race.
     */
    public function resolve(string $ownerType, int $ownerId, AccountKind $kind, string $currency): LedgerAccount
    {
        return LedgerAccount::query()->firstOrCreate([
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'kind' => $kind->value,
            'currency' => $currency,
        ]);
    }
}
```

`app/Modules/Ledger/Queries/Balances.php`:

```php
<?php

namespace App\Modules\Ledger\Queries;

use App\Modules\Ledger\Enums\AccountKind;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Models\LedgerEntry;
use App\Support\Money;

final class Balances
{
    /**
     * Debits minus credits. Positive on a receivable means the tenant owes; negative on a payable means
     * the landlord is owed.
     */
    public function of(LedgerAccount $account): Money
    {
        $balance = LedgerEntry::query()
            ->where('ledger_account_id', $account->id)
            ->selectRaw("coalesce(sum(case when direction = 'debit' then amount else -amount end), 0) as balance")
            ->value('balance');

        return Money::of((int) $balance, $account->currency);
    }

    public function ofOwner(string $ownerType, int $ownerId, AccountKind $kind, string $currency): Money
    {
        $account = LedgerAccount::query()
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId)
            ->where('kind', $kind->value)
            ->where('currency', $currency)
            ->first();

        return $account === null ? Money::zero($currency) : $this->of($account);
    }
}
```

- [ ] **Step 6: Run tests to verify they pass**

Run: `php artisan test --env=testing tests/Feature/Ledger tests/Feature/ModuleBoundaryTest.php`
Expected: PASS.

- [ ] **Step 7: Full suite, lint, analyse, commit**

```bash
php artisan test --env=testing
vendor/bin/pint --dirty
vendor/bin/phpstan analyse --memory-limit=1G
git add app/Modules/Ledger database/migrations/2026_12_08_000011_create_ledger_tables.php tests/Feature/Ledger tests/Feature/ModuleBoundaryTest.php
git commit -m "feat(ledger): append-only double-entry ledger with balanced posting"
```

---

### Task 3: Lease last day, `billing_starts_on` + backfill, overlap fix, `LeaseCreated` event

**Files:**
- Create: `database/migrations/2026_12_08_000010_add_billing_dates_to_leases_table.php`, `app/Modules/Tenancy/Enums/BillingStart.php`, `app/Modules/Tenancy/Exceptions/BillingStartNotAllowedException.php`, `app/Modules/Tenancy/Exceptions/PeriodOutOfRangeException.php`, `app/Modules/Tenancy/Events/LeaseCreated.php`, `app/Modules/Tenancy/Http/Requests/EndLeaseRequest.php`, `tests/Feature/Tenancy/LeaseTerminationTest.php`, `tests/Feature/Tenancy/BillingStartBackfillTest.php`
- Modify: `app/Modules/Tenancy/Models/Lease.php`, `app/Modules/Tenancy/Enums/LeasePeriod.php`, `app/Modules/Tenancy/Actions/CreateLease.php`, `app/Modules/Tenancy/Actions/EndLease.php`, `app/Modules/Tenancy/Console/SyncLeaseStatuses.php`, `app/Modules/Tenancy/Queries/LandlordOverview.php`, `app/Modules/Tenancy/Http/Controllers/MyHomesController.php`, `app/Modules/Tenancy/Http/Requests/LeaseRequest.php`, `app/Modules/Tenancy/Http/Controllers/LeaseController.php`, `app/Modules/Tenancy/Http/Controllers/TenantController.php`, `database/factories/LeaseFactory.php`, `resources/js/components/confirm-action.tsx`, `resources/js/pages/tenants/show.tsx`, `resources/js/pages/leases/create.tsx`, `resources/js/types/portfolio.ts`, `tests/Feature/Tenancy/LeaseTest.php`, `tests/Feature/Tenancy/ManagerTenancyAccessTest.php`, `tests/Feature/Tenancy/SyncLeaseStatusesTest.php`
- Test: `tests/Feature/Tenancy/LeaseTerminationTest.php`, `tests/Feature/Tenancy/BillingStartBackfillTest.php`, `tests/Feature/Tenancy`

**Interfaces:**
- Consumes: `BusinessDate::today()`, `LeasePolicy::update()`, `ManagerAudit`, `LeaseOverlapException`.
- Produces:
  - `leases.terminated_on` (date, nullable; tenant's inclusive last day; `starts_on - 1 day` marks a cancelled zero-length lease, Task 13) and `leases.billing_starts_on` (date, not null, `>= starts_on`, always a period boundary). Migration `000010` backfills both with frozen query-builder code (no app classes): active leases bill from the next period start after today (Lagos); upcoming and ended leases from `starts_on`; pre-3a leases ended before they started get the cancelled marker.
  - `Lease::$terminated_on: ?CarbonImmutable`, `Lease::$billing_starts_on: CarbonImmutable`, `Lease::clampToTerm(CarbonImmutable): CarbonImmutable`, `Lease::lastDay(): CarbonImmutable` (`terminated_on ?? ends_on`), `Lease::isCancelled(): bool` (last day before start), `Lease::firstPeriodEnd(): CarbonImmutable`.
  - `LeasePeriod::months(): int` (12, 6, 3, 1); `LeasePeriod::currentStart(CarbonImmutable $startsOn, CarbonImmutable $day): CarbonImmutable` (last start <= day, `starts_on` if day is earlier); `LeasePeriod::firstStartAfter(CarbonImmutable $startsOn, CarbonImmutable $day): CarbonImmutable`; both throw `PeriodOutOfRangeException` (extends `InvalidArgumentException`) past 1200 periods; `LeasePeriod::isPeriodStart(CarbonImmutable $startsOn, CarbonImmutable $date): bool`.
  - `enum BillingStart: string { LeaseStart='lease_start'; CurrentPeriod='current_period'; NextPeriod='next_period'; label(): string; static options(): list<array{value: string, label: string}> }`
  - `App\Modules\Tenancy\Events\LeaseCreated { public readonly Lease $lease }`, dispatched inside the `CreateLease` transaction after save.
  - `CreateLease::handle(Unit, Tenant, CarbonImmutable $startsOn, CarbonImmutable $endsOn, LeasePeriod, Money $rent, BillingStart $billingStart = BillingStart::LeaseStart): Lease` (throws `BillingStartNotAllowedException` for a non-`lease_start` choice on an upcoming lease)
  - `EndLease::handle(Lease $lease, ?CarbonImmutable $lastDay): void`: sets, changes or (with `null`) clears `terminated_on` on an active lease; a first last day before today ends the lease now, otherwise it stays active; a changed last day must be >= today; refuses upcoming (`Cancel an upcoming lease instead of ending it.`) and ended leases; overlap-checks the new last day against the unit's other leases (`LeaseOverlapException`). Locks the unit row, then the lease row (same order as `CreateLease`).
  - `leases:sync-statuses` ends leases whose `coalesce(terminated_on, ends_on) < today`; `CreateLease` stale-ending uses the same date. Dashboard "ending soon" and My homes use the last day.
  - Overlap: a lease blocks `[starts_on, coalesce(terminated_on, ends_on)]` inclusive; zero-length (cancelled) leases never block.
  - `POST leases/{lease}/end` accepts optional `terminated_on` (`Y-m-d`) or `undo=1`; audit `lease.ended` (first last day) or `lease.last_day_changed` (change or undo). `POST leases` takes `billing_start` (`lease_start` | `current_period` | `next_period`): required when `starts_on <= today` (message `Choose which rent periods to bill.`), only `lease_start` for upcoming leases, `lease_start` when omitted for an upcoming lease. `leases.create` gets `billingStarts` options and `today` props.
  - `ConfirmAction` accepts optional `children` (extra form fields rendered above the buttons).
  - tenants.show lease rows gain `terminated_on: string|null`, `default_last_day: string`, `min_last_day: string` (today), `can_change_last_day: bool`; `can_end` is true only for active leases without a last day.

- [ ] **Step 1: Write the failing tests**

Create `tests/Feature/Tenancy/LeaseTerminationTest.php`:

```php
<?php

namespace Tests\Feature\Tenancy;

use App\Modules\Admin\Models\AuditLog;
use App\Modules\Billing\Actions\GenerateInvoices;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\ManagerScope;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Events\LeaseCreated;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\CreatesLandlords;
use Tests\Concerns\CreatesManagers;
use Tests\TestCase;

class LeaseTerminationTest extends TestCase
{
    use CreatesLandlords, CreatesManagers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-15 10:00:00', 'Africa/Lagos'));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function lease(array $attributes = []): Lease
    {
        $landlord = $this->createLandlord();
        $unit = Unit::factory()->for(Property::factory()->for($landlord))->create();

        return Lease::factory()->for($unit)->for(Tenant::factory()->for($landlord))->create($attributes);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(Lease $lease, array $overrides = []): array
    {
        return array_merge([
            'unit_id' => $lease->unit_id,
            'tenant_id' => $lease->tenant_id,
            'starts_on' => '2027-03-01',
            'ends_on' => '2028-02-29',
            'period' => 'annual',
            'rent' => '1,000,000',
        ], $overrides);
    }

    public function test_ending_defaults_the_last_day_to_today_and_the_lease_ends_after_it(): void
    {
        $lease = $this->lease();

        $this->actingAs($lease->tenant->landlord->owner)->post(route('leases.end', $lease))->assertSessionHasNoErrors();

        $lease->refresh();
        $this->assertSame(LeaseStatus::Active, $lease->status);
        $this->assertSame('2027-01-15', $lease->terminated_on?->toDateString());
        $this->assertSame('2027-01-15', $lease->lastDay()->toDateString());

        $this->travelTo(Carbon::parse('2027-01-16 00:05:00', 'Africa/Lagos'));
        $this->artisan('leases:sync-statuses')->assertSuccessful();
        $this->assertSame(LeaseStatus::Ended, $lease->fresh()?->status);
    }

    public function test_future_last_day_keeps_the_lease_active_and_a_past_one_ends_it_now(): void
    {
        $future = $this->lease();
        $this->actingAs($future->tenant->landlord->owner)
            ->post(route('leases.end', $future), ['terminated_on' => '2027-03-31'])
            ->assertSessionHasNoErrors();
        $this->assertSame('2027-03-31', $future->fresh()?->terminated_on?->toDateString());
        $this->assertSame(LeaseStatus::Active, $future->fresh()?->status);

        $past = $this->lease();
        $this->actingAs($past->tenant->landlord->owner)
            ->post(route('leases.end', $past), ['terminated_on' => '2027-01-10'])
            ->assertSessionHasNoErrors();
        $this->assertSame(LeaseStatus::Ended, $past->fresh()?->status);
        $this->assertNotNull($past->fresh()?->ended_at);
    }

    public function test_last_day_must_fall_within_the_lease(): void
    {
        $lease = $this->lease();
        $owner = $lease->tenant->landlord->owner;

        $this->actingAs($owner)->post(route('leases.end', $lease), ['terminated_on' => '2026-12-31'])
            ->assertSessionHasErrors(['terminated_on' => 'The last day cannot be before the lease starts.']);
        $this->actingAs($owner)->post(route('leases.end', $lease), ['terminated_on' => '2028-01-01'])
            ->assertSessionHasErrors(['terminated_on' => 'The last day cannot be after the lease ends.']);
        $this->actingAs($owner)->post(route('leases.end', $lease), ['terminated_on' => 'soon'])
            ->assertSessionHasErrors('terminated_on');

        $this->assertSame(LeaseStatus::Active, $lease->fresh()?->status);
        $this->assertNull($lease->fresh()?->terminated_on);
    }

    public function test_an_upcoming_lease_cannot_be_ended(): void
    {
        $lease = $this->lease(['starts_on' => '2027-03-01', 'ends_on' => '2027-12-31', 'status' => LeaseStatus::Upcoming]);

        $this->actingAs($lease->tenant->landlord->owner)->post(route('leases.end', $lease))
            ->assertSessionHasErrors(['lease' => 'Cancel an upcoming lease instead of ending it.']);

        $this->assertNull($lease->fresh()?->terminated_on);
        $this->actingAs($lease->tenant->landlord->owner)->get(route('tenants.show', $lease->tenant))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('leases.0.can_end', false)->where('leases.0.can_change_last_day', false));
    }

    public function test_last_day_can_be_changed_or_cleared_while_the_lease_is_active(): void
    {
        $lease = $this->lease(['period' => LeasePeriod::Monthly]);
        $landlord = $lease->tenant->landlord;
        $landlord->forceFill(['invoice_lead_days' => 60])->save();
        $manager = $this->createManager($landlord, ManagerScope::All, [LandlordPermission::TenantsView, LandlordPermission::LeasesManage])->manager;

        $this->actingAs($manager)->post(route('leases.end', $lease), ['terminated_on' => '2027-03-31'])->assertSessionHasNoErrors();
        app(GenerateInvoices::class)->handle($lease);
        $this->assertSame(3, Invoice::where('lease_id', $lease->id)->count());

        // Moving it earlier keeps already-issued invoices (the landlord voids them if needed).
        $this->actingAs($manager)->post(route('leases.end', $lease), ['terminated_on' => '2027-02-28'])->assertSessionHasNoErrors();
        $this->assertSame('2027-02-28', $lease->fresh()?->terminated_on?->toDateString());
        $this->assertSame(LeaseStatus::Active, $lease->fresh()?->status);
        $this->assertSame(3, Invoice::where('lease_id', $lease->id)->count());
        $log = AuditLog::query()->where('action', 'lease.last_day_changed')->firstOrFail();
        $this->assertSame(['status' => 'active', 'terminated_on' => '2027-03-31'], $log->before);
        $this->assertSame(['status' => 'active', 'terminated_on' => '2027-02-28'], $log->after);

        $this->actingAs($manager)->post(route('leases.end', $lease), ['terminated_on' => '2027-01-10'])
            ->assertSessionHasErrors(['lease' => 'A new last day cannot be in the past.']);

        $this->actingAs($manager)->post(route('leases.end', $lease), ['undo' => '1'])->assertSessionHasNoErrors();
        $this->assertNull($lease->fresh()?->terminated_on);
        $this->assertSame(LeaseStatus::Active, $lease->fresh()?->status);

        $this->actingAs($manager)->post(route('leases.end', $lease), ['undo' => '1'])
            ->assertSessionHasErrors(['lease' => 'This lease has no last day to undo.']);
    }

    public function test_moving_or_clearing_the_last_day_respects_the_next_lease(): void
    {
        $lease = $this->lease();
        $owner = $lease->tenant->landlord->owner;
        $this->actingAs($owner)->post(route('leases.end', $lease), ['terminated_on' => '2027-03-31'])->assertSessionHasNoErrors();
        $this->actingAs($owner)->post(route('leases.store'), $this->payload($lease, ['starts_on' => '2027-04-01', 'ends_on' => '2028-03-31']))
            ->assertSessionHasNoErrors();

        $this->actingAs($owner)->post(route('leases.end', $lease), ['undo' => '1'])
            ->assertSessionHasErrors(['lease' => 'This unit already has a lease in that period.']);
        $this->actingAs($owner)->post(route('leases.end', $lease), ['terminated_on' => '2027-04-15'])
            ->assertSessionHasErrors(['lease' => 'This unit already has a lease in that period.']);
        $this->actingAs($owner)->post(route('leases.end', $lease), ['terminated_on' => '2027-03-20'])
            ->assertSessionHasNoErrors();
    }

    public function test_last_day_blocks_new_leases_through_that_day_inclusive(): void
    {
        $lease = $this->lease();
        $owner = $lease->tenant->landlord->owner;
        $this->actingAs($owner)->post(route('leases.end', $lease), ['terminated_on' => '2027-02-28'])->assertSessionHasNoErrors();

        $this->actingAs($owner)->post(route('leases.store'), $this->payload($lease, ['starts_on' => '2027-02-28', 'ends_on' => '2028-02-27']))
            ->assertSessionHasErrors(['starts_on' => 'This unit already has a lease in that period.']);
        $this->actingAs($owner)->post(route('leases.store'), $this->payload($lease))
            ->assertSessionHasNoErrors();

        $this->assertSame(2, Lease::where('unit_id', $lease->unit_id)->count());
    }

    public function test_backdated_lease_cannot_overlap_a_naturally_ended_lease(): void
    {
        $lease = $this->lease(['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'status' => LeaseStatus::Ended]);

        $this->actingAs($lease->tenant->landlord->owner)
            ->post(route('leases.store'), $this->payload($lease, ['starts_on' => '2026-06-01', 'ends_on' => '2027-05-31', 'billing_start' => 'lease_start']))
            ->assertSessionHasErrors('starts_on');
    }

    public function test_billing_start_is_a_period_boundary_computed_from_the_choice(): void
    {
        $cases = [
            // [starts_on, ends_on, period, billing_start, expected billing_starts_on]; today is 2027-01-15.
            ['2026-07-01', '2027-06-30', 'monthly', 'lease_start', '2026-07-01'],
            ['2026-06-01', '2027-05-31', 'monthly', 'current_period', '2027-01-01'],
            ['2026-06-01', '2027-05-31', 'monthly', 'next_period', '2027-02-01'],
            ['2026-12-15', '2027-12-14', 'monthly', 'current_period', '2027-01-15'],
            ['2026-12-15', '2027-12-14', 'monthly', 'next_period', '2027-02-15'],
            ['2026-10-01', '2027-09-30', 'quarterly', 'current_period', '2027-01-01'],
            ['2026-10-01', '2027-09-30', 'quarterly', 'next_period', '2027-04-01'],
            ['2027-04-01', '2028-03-31', 'annual', null, '2027-04-01'],
            ['2027-04-01', '2028-03-31', 'annual', 'lease_start', '2027-04-01'],
        ];

        foreach ($cases as [$startsOn, $endsOn, $period, $choice, $expected]) {
            $existing = $this->lease(['starts_on' => '2025-01-01', 'ends_on' => '2025-12-31', 'status' => LeaseStatus::Ended]);
            $payload = ['starts_on' => $startsOn, 'ends_on' => $endsOn, 'period' => $period];
            if ($choice !== null) {
                $payload['billing_start'] = $choice;
            }

            $this->actingAs($existing->tenant->landlord->owner)
                ->post(route('leases.store'), $this->payload($existing, $payload))
                ->assertSessionHasNoErrors();

            $lease = Lease::where('unit_id', $existing->unit_id)->where('starts_on', $startsOn)->firstOrFail();
            $this->assertSame($expected, $lease->billing_starts_on->toDateString(), "{$startsOn} {$period} {$choice}");
            $this->assertTrue($lease->period->isPeriodStart($lease->starts_on, $lease->billing_starts_on));
        }

        $existing = $this->lease(['starts_on' => '2025-01-01', 'ends_on' => '2025-12-31', 'status' => LeaseStatus::Ended]);
        $owner = $existing->tenant->landlord->owner;

        // A lease that already started must state explicitly whether its current period is billed.
        $this->actingAs($owner)
            ->post(route('leases.store'), $this->payload($existing, ['starts_on' => '2026-06-01', 'ends_on' => '2027-05-31', 'period' => 'monthly']))
            ->assertSessionHasErrors(['billing_start' => 'Choose which rent periods to bill.']);
        $this->actingAs($owner)
            ->post(route('leases.store'), $this->payload($existing, ['billing_start' => '2027-01-15']))
            ->assertSessionHasErrors('billing_start');

        // Upcoming leases (the payload starts 2027-03-01) are only billed from their start.
        foreach (['current_period', 'next_period'] as $choice) {
            $this->actingAs($owner)
                ->post(route('leases.store'), $this->payload($existing, ['billing_start' => $choice]))
                ->assertSessionHasErrors(['billing_start' => 'A lease that has not started yet is billed from its start.']);
        }
        $this->assertSame(1, Lease::where('unit_id', $existing->unit_id)->count());
    }

    public function test_period_boundary_helpers(): void
    {
        $startsOn = CarbonImmutable::parse('2027-01-31');

        $this->assertSame('2027-02-28', LeasePeriod::Monthly->firstStartAfter($startsOn, CarbonImmutable::parse('2027-02-10'))->toDateString());
        $this->assertSame('2027-03-31', LeasePeriod::Monthly->firstStartAfter($startsOn, CarbonImmutable::parse('2027-02-28'))->toDateString());
        $this->assertSame('2027-01-31', LeasePeriod::Monthly->firstStartAfter($startsOn, CarbonImmutable::parse('2027-01-01'))->toDateString());
        $this->assertSame('2027-02-28', LeasePeriod::Monthly->currentStart($startsOn, CarbonImmutable::parse('2027-03-30'))->toDateString());
        $this->assertSame('2027-03-31', LeasePeriod::Monthly->currentStart($startsOn, CarbonImmutable::parse('2027-03-31'))->toDateString());
        $this->assertSame('2027-01-31', LeasePeriod::Monthly->currentStart($startsOn, CarbonImmutable::parse('2026-12-01'))->toDateString());
        $this->assertTrue(LeasePeriod::Monthly->isPeriodStart($startsOn, CarbonImmutable::parse('2027-04-30')));
        $this->assertFalse(LeasePeriod::Monthly->isPeriodStart($startsOn, CarbonImmutable::parse('2027-04-29')));
        $this->assertFalse(LeasePeriod::Annual->isPeriodStart($startsOn, CarbonImmutable::parse('2027-02-28')));
    }

    public function test_lease_created_event_is_dispatched(): void
    {
        Event::fake([LeaseCreated::class]);
        $existing = $this->lease(['starts_on' => '2025-01-01', 'ends_on' => '2025-12-31', 'status' => LeaseStatus::Ended]);

        $this->actingAs($existing->tenant->landlord->owner)->post(route('leases.store'), $this->payload($existing))
            ->assertSessionHasNoErrors();

        $created = Lease::where('starts_on', '2027-03-01')->firstOrFail();
        Event::assertDispatched(LeaseCreated::class, fn (LeaseCreated $event) => $event->lease->is($created));
    }

    public function test_tenant_page_offers_end_and_change_actions(): void
    {
        $lease = $this->lease();
        $owner = $lease->tenant->landlord->owner;

        $this->actingAs($owner)->get(route('tenants.show', $lease->tenant))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('leases.0.default_last_day', '2027-01-15')
                ->where('leases.0.terminated_on', null)
                ->where('leases.0.can_end', true)
                ->where('leases.0.can_change_last_day', false));

        $this->actingAs($owner)->post(route('leases.end', $lease), ['terminated_on' => '2027-03-31']);

        $this->actingAs($owner)->get(route('tenants.show', $lease->tenant))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('leases.0.terminated_on', '2027-03-31')
                ->where('leases.0.can_end', false)
                ->where('leases.0.can_change_last_day', true)
                ->where('leases.0.min_last_day', '2027-01-15'));
    }
}
```

Create `tests/Feature/Tenancy/BillingStartBackfillTest.php` (runs migration `000010` down and up again over existing leases):

```php
<?php

namespace Tests\Feature\Tenancy;

use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Models\Lease;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class BillingStartBackfillTest extends TestCase
{
    use RefreshDatabase;

    public function test_existing_leases_get_a_billing_start_and_last_day(): void
    {
        $this->travelTo(Carbon::parse('2027-01-15 10:00:00', 'Africa/Lagos'));
        $monthly = Lease::factory()->create(['starts_on' => '2026-03-01', 'ends_on' => '2027-02-28', 'period' => LeasePeriod::Monthly, 'status' => LeaseStatus::Active]);
        $quarterly = Lease::factory()->create(['starts_on' => '2026-11-10', 'ends_on' => '2027-11-09', 'period' => LeasePeriod::Quarterly, 'status' => LeaseStatus::Active]);
        $upcoming = Lease::factory()->create(['starts_on' => '2027-03-01', 'ends_on' => '2028-02-29', 'status' => LeaseStatus::Upcoming]);
        $ended = Lease::factory()->create(['starts_on' => '2025-01-01', 'ends_on' => '2025-12-31', 'status' => LeaseStatus::Ended, 'ended_at' => '2026-01-01 00:00:00']);
        $endedEarly = Lease::factory()->create(['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'status' => LeaseStatus::Ended, 'ended_at' => '2026-06-10 12:00:00']);
        $endedBeforeStart = Lease::factory()->create(['starts_on' => '2027-03-01', 'ends_on' => '2028-02-29', 'status' => LeaseStatus::Ended, 'ended_at' => '2027-01-10 12:00:00']);

        /** @var Migration $migration */
        $migration = require database_path('migrations/2026_12_08_000010_add_billing_dates_to_leases_table.php');
        $migration->down();
        $migration->up();

        // Active leases bill from the next period start after today (rent is due in advance).
        $this->assertSame('2027-02-01', $monthly->fresh()?->billing_starts_on->toDateString());
        $this->assertSame('2027-02-10', $quarterly->fresh()?->billing_starts_on->toDateString());
        $this->assertSame('2027-03-01', $upcoming->fresh()?->billing_starts_on->toDateString());
        $this->assertSame('2025-01-01', $ended->fresh()?->billing_starts_on->toDateString());
        $this->assertNull($ended->fresh()?->terminated_on);
        $this->assertSame('2026-06-10', $endedEarly->fresh()?->terminated_on?->toDateString());
        $this->assertSame('2027-02-28', $endedBeforeStart->fresh()?->terminated_on?->toDateString());
        $this->assertTrue($endedBeforeStart->fresh()?->isCancelled());
    }
}
```

In `tests/Feature/Tenancy/LeaseTest.php`:
- add `'billing_start' => 'lease_start',` to the array in the `payload()` helper (leases that already started must choose; `lease_start` is valid for every lease)
- replace `test_landlord_can_end_lease`, `test_upcoming_lease_can_be_ended` and `test_unit_can_be_leased_again_after_lease_ended_early`:

```php
    public function test_landlord_can_end_lease(): void
    {
        [$landlord, $unit, $tenant] = $this->setUpLandlord();
        $lease = Lease::factory()->for($unit)->for($tenant)->create();

        $this->actingAs($landlord->owner)->post(route('leases.end', $lease), ['terminated_on' => '2027-01-14'])->assertRedirect();

        $lease->refresh();
        $this->assertSame(LeaseStatus::Ended, $lease->status);
        $this->assertNotNull($lease->ended_at);
        $this->assertSame('2027-01-14', $lease->terminated_on?->toDateString());

        $this->actingAs($landlord->owner)->post(route('leases.end', $lease))->assertSessionHasErrors('lease');
    }

    /**
     * Upcoming leases are cancelled (Task 13), never ended.
     */
    public function test_upcoming_lease_can_be_ended(): void
    {
        [$landlord, $unit, $tenant] = $this->setUpLandlord();
        $lease = Lease::factory()->for($unit)->for($tenant)->create([
            'starts_on' => '2027-03-01', 'ends_on' => '2027-12-31', 'status' => LeaseStatus::Upcoming,
        ]);

        $this->actingAs($landlord->owner)->post(route('leases.end', $lease))
            ->assertSessionHasErrors(['lease' => 'Cancel an upcoming lease instead of ending it.']);

        $this->assertSame(LeaseStatus::Upcoming, $lease->fresh()->status);
        $this->assertNull($lease->fresh()->terminated_on);
    }

    /**
     * An early-ended lease occupies the unit up to and including its last day (terminated_on).
     */
    public function test_unit_can_be_leased_again_after_lease_ended_early(): void
    {
        [$landlord, $unit, $tenant] = $this->setUpLandlord();
        $lease = Lease::factory()->for($unit)->for($tenant)->create([
            'starts_on' => '2027-01-01', 'ends_on' => '2027-12-31', 'status' => LeaseStatus::Active,
        ]);

        $this->actingAs($landlord->owner)->post(route('leases.end', $lease), ['terminated_on' => '2027-01-14'])
            ->assertSessionHasNoErrors();

        $this->actingAs($landlord->owner)->post(route('leases.store'), $this->payload($unit, $tenant, [
            'starts_on' => '2027-01-15', 'ends_on' => '2028-01-14',
        ]))->assertSessionHasNoErrors();

        $this->assertSame(2, Lease::where('unit_id', $unit->id)->count());
        $this->assertSame(LeaseStatus::Active, Lease::where('starts_on', '2027-01-15')->first()->status);
    }
```

In `tests/Feature/Tenancy/ManagerTenancyAccessTest.php`, `test_manager_can_end_leases_only_in_scope`, end lease A with a past last day and replace the `after` assertion:

```php
        $this->actingAs($manager)->post(route('leases.end', $leaseA), ['terminated_on' => '2027-01-14'])->assertRedirect();
```

```php
        $this->assertSame(['status' => 'ended', 'terminated_on' => '2027-01-14'], $log->after);
```

Add to `tests/Feature/Tenancy/SyncLeaseStatusesTest.php`:

```php
    public function test_lease_with_a_last_day_ends_the_day_after_it(): void
    {
        $this->travelTo(Carbon::parse('2027-02-01 00:05:00', 'Africa/Lagos'));
        $lastDayYesterday = Lease::factory()->create(['terminated_on' => '2027-01-31', 'status' => LeaseStatus::Active]);
        $lastDayToday = Lease::factory()->create(['terminated_on' => '2027-02-01', 'status' => LeaseStatus::Active]);

        $this->artisan('leases:sync-statuses')->assertSuccessful();

        $this->assertSame(LeaseStatus::Ended, $lastDayYesterday->fresh()?->status);
        $this->assertSame(LeaseStatus::Active, $lastDayToday->fresh()?->status);
    }
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test --env=testing tests/Feature/Tenancy`
Expected: FAIL (no `terminated_on` column, `LeaseCreated` missing, overlap ignores ended leases, no change/undo path).

- [ ] **Step 3: Migration**

Create `database/migrations/2026_12_08_000010_add_billing_dates_to_leases_table.php`. The backfill uses the query builder and its own period math on purpose, so later model changes never alter this migration (pending Margaret, decision 8):

```php
<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Frozen copy of LeasePeriod::months() as of this migration. */
    private const MONTHS = ['annual' => 12, 'biannual' => 6, 'quarterly' => 3, 'monthly' => 1];

    public function up(): void
    {
        Schema::table('leases', function (Blueprint $table) {
            $table->date('terminated_on')->nullable();
            $table->date('billing_starts_on')->nullable();
        });

        DB::statement('UPDATE leases SET billing_starts_on = starts_on');

        // Leases ended early before this column existed: their last day is the (Lagos) day they were ended; ended
        // before they started means cancelled (zero-length marker starts_on - 1).
        DB::statement(<<<'SQL'
            UPDATE leases
            SET terminated_on = CASE
                WHEN ((ended_at AT TIME ZONE 'UTC') AT TIME ZONE 'Africa/Lagos')::date < starts_on THEN starts_on - 1
                ELSE ((ended_at AT TIME ZONE 'UTC') AT TIME ZONE 'Africa/Lagos')::date
            END
            WHERE status = 'ended'
              AND ended_at IS NOT NULL
              AND ((ended_at AT TIME ZONE 'UTC') AT TIME ZONE 'Africa/Lagos')::date < ends_on
            SQL);

        // Active leases bill from the next period start after today: rent is due in advance, so the current
        // period is already due and usually paid outside Ibudo.
        $today = CarbonImmutable::now((string) config('ibudo.timezone'))->toDateString();

        DB::table('leases')->where('status', 'active')->orderBy('id')->each(function (stdClass $lease) use ($today): void {
            $startsOn = CarbonImmutable::parse((string) $lease->starts_on);
            $step = self::MONTHS[(string) $lease->period] ?? 12;
            $next = $startsOn;

            for ($k = 1; $k <= 1200 && $next->toDateString() <= $today; $k++) {
                $next = $startsOn->addMonthsNoOverflow($k * $step);
            }

            DB::table('leases')->where('id', $lease->id)->update(['billing_starts_on' => $next->toDateString()]);
        });

        DB::statement('ALTER TABLE leases ALTER COLUMN billing_starts_on SET NOT NULL');
        DB::statement('ALTER TABLE leases ADD CONSTRAINT leases_terminated_on_within_term CHECK (terminated_on IS NULL OR (terminated_on >= starts_on - 1 AND terminated_on <= ends_on))');
        DB::statement('ALTER TABLE leases ADD CONSTRAINT leases_billing_starts_on_check CHECK (billing_starts_on >= starts_on)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE leases DROP CONSTRAINT IF EXISTS leases_billing_starts_on_check');
        DB::statement('ALTER TABLE leases DROP CONSTRAINT IF EXISTS leases_terminated_on_within_term');

        Schema::table('leases', function (Blueprint $table) {
            $table->dropColumn(['terminated_on', 'billing_starts_on']);
        });
    }
};
```

- [ ] **Step 4: Model, enum, event, factory**

In `app/Modules/Tenancy/Enums/LeasePeriod.php` add:

```php
    /**
     * Length of one billing period in months.
     */
    public function months(): int
    {
        return match ($this) {
            self::Annual => 12,
            self::Biannual => 6,
            self::Quarterly => 3,
            self::Monthly => 1,
        };
    }

    /**
     * The start of the period containing $day (the last period start <= $day), counted from $startsOn without
     * drift. Returns $startsOn when $day is before it.
     */
    public function currentStart(CarbonImmutable $startsOn, CarbonImmutable $day): CarbonImmutable
    {
        return $this->startNear($startsOn, $day, false);
    }

    /**
     * The first period start (counted from $startsOn, never drifting) strictly after $day.
     */
    public function firstStartAfter(CarbonImmutable $startsOn, CarbonImmutable $day): CarbonImmutable
    {
        return $this->startNear($startsOn, $day, true);
    }

    private function startNear(CarbonImmutable $startsOn, CarbonImmutable $day, bool $after): CarbonImmutable
    {
        $target = $day->toDateString();
        $previous = $startsOn;

        for ($k = 0; $k < 1200; $k++) {
            $start = $startsOn->addMonthsNoOverflow($k * $this->months());

            if ($start->toDateString() > $target) {
                return $after || $k === 0 ? $start : $previous;
            }

            $previous = $start;
        }

        throw new PeriodOutOfRangeException('The lease dates are too far apart to work out its rent periods.');
    }

    /**
     * Whether $date is the start of some period of a lease starting on $startsOn.
     */
    public function isPeriodStart(CarbonImmutable $startsOn, CarbonImmutable $date): bool
    {
        $target = $date->toDateString();

        for ($k = 0; $k < 1200; $k++) {
            $start = $startsOn->addMonthsNoOverflow($k * $this->months())->toDateString();

            if ($start >= $target) {
                return $start === $target;
            }
        }

        return false;
    }
```

(add `use Carbon\CarbonImmutable;` and `use App\Modules\Tenancy\Exceptions\PeriodOutOfRangeException;` to `LeasePeriod.php`).

Create `app/Modules/Tenancy/Exceptions/PeriodOutOfRangeException.php` and `app/Modules/Tenancy/Exceptions/BillingStartNotAllowedException.php` (both extend `InvalidArgumentException`, so the controller can map each to its own field):

```php
<?php

namespace App\Modules\Tenancy\Exceptions;

use InvalidArgumentException;

final class PeriodOutOfRangeException extends InvalidArgumentException {}
```

```php
<?php

namespace App\Modules\Tenancy\Exceptions;

use InvalidArgumentException;

final class BillingStartNotAllowedException extends InvalidArgumentException
{
    public function __construct()
    {
        parent::__construct('A lease that has not started yet is billed from its start.');
    }
}
```

Create `app/Modules/Tenancy/Enums/BillingStart.php`:

```php
<?php

namespace App\Modules\Tenancy\Enums;

/**
 * Where billing starts for a new lease. The date is always computed server-side and is a period boundary.
 * Upcoming leases only allow LeaseStart. Leases that already started must choose explicitly (no default).
 */
enum BillingStart: string
{
    case LeaseStart = 'lease_start';
    case CurrentPeriod = 'current_period';
    case NextPeriod = 'next_period';

    public function label(): string
    {
        return match ($this) {
            self::LeaseStart => 'Bill every period from the lease start',
            self::CurrentPeriod => 'Bill from the current period (earlier periods are settled)',
            self::NextPeriod => 'Tenant has paid for the current period',
        };
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $start) => ['value' => $start->value, 'label' => $start->label()], self::cases());
    }
}
```

In `app/Modules/Tenancy/Models/Lease.php` add to the class docblock (after `@property Carbon|null $ended_at`):

```php
 * @property CarbonImmutable|null $terminated_on
 * @property CarbonImmutable $billing_starts_on
```

add to `casts()`:

```php
            'terminated_on' => 'immutable_date',
            'billing_starts_on' => 'immutable_date',
```

and add these methods after `tenant()`:

```php
    /**
     * The tenant's last day in the unit: the termination date when ended early, else the contract end.
     */
    public function lastDay(): CarbonImmutable
    {
        return $this->terminated_on ?? $this->ends_on;
    }

    /**
     * Clamp a date into this lease's term (compared as Y-m-d strings; dates are UTC-midnight casts).
     */
    public function clampToTerm(CarbonImmutable $date): CarbonImmutable
    {
        $day = $date->toDateString();

        if ($day < $this->starts_on->toDateString()) {
            return $this->starts_on;
        }

        if ($day > $this->ends_on->toDateString()) {
            return $this->ends_on;
        }

        return CarbonImmutable::parse($day);
    }

    /**
     * A cancelled lease is zero-length: its last day is before its start. It never blocks the unit or bills.
     */
    public function isCancelled(): bool
    {
        return $this->terminated_on !== null
            && $this->terminated_on->toDateString() < $this->starts_on->toDateString();
    }

    /**
     * Last day of the first rent period (capped at ends_on). Cancelling is allowed up to this day (Task 13).
     */
    public function firstPeriodEnd(): CarbonImmutable
    {
        $end = $this->starts_on->addMonthsNoOverflow($this->period->months())->subDay();

        return $end->toDateString() > $this->ends_on->toDateString() ? $this->ends_on : $end;
    }
```

Create `app/Modules/Tenancy/Events/LeaseCreated.php`:

```php
<?php

namespace App\Modules\Tenancy\Events;

use App\Modules\Tenancy\Models\Lease;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched inside the lease-creation transaction, so listeners run atomically with the insert.
 */
final class LeaseCreated
{
    use Dispatchable;

    public function __construct(public readonly Lease $lease) {}
}
```

In `database/factories/LeaseFactory.php` add after `'starts_on' => '2027-01-01',`:

```php
            'billing_starts_on' => fn (array $attributes) => $attributes['starts_on'],
```

- [ ] **Step 5: Actions**

Replace `app/Modules/Tenancy/Actions/EndLease.php`:

```php
<?php

namespace App\Modules\Tenancy\Actions;

use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Exceptions\LeaseOverlapException;
use App\Modules\Tenancy\Models\Lease;
use App\Support\BusinessDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

final class EndLease
{
    /**
     * Set, change or (with null) clear the tenant's inclusive last day on an active lease. A first last day before
     * today ends the lease now; otherwise it stays active and leases:sync-statuses ends it once today > last day
     * (occupancy follows the status). A changed last day must be today or later. Issued invoices are never touched,
     * including ones past a last day moved earlier (the landlord voids them). Upcoming leases are cancelled instead.
     *
     * @throws LeaseOverlapException when the new last day runs into the unit's next lease
     */
    public function handle(Lease $lease, ?CarbonImmutable $lastDay): void
    {
        $day = $lastDay?->toDateString();

        if ($day !== null && ($day < $lease->starts_on->toDateString() || $day > $lease->ends_on->toDateString())) {
            throw new InvalidArgumentException('The last day must fall within the lease dates.');
        }

        DB::transaction(function () use ($lease, $day): void {
            // Same lock order as CreateLease (unit, then lease), so lease creation and last-day changes serialize.
            Unit::query()->whereKey($lease->unit_id)->lockForUpdate()->firstOrFail();
            $locked = Lease::query()->whereKey($lease->id)->lockForUpdate()->firstOrFail();
            $today = BusinessDate::today()->toDateString();

            if ($locked->status === LeaseStatus::Ended) {
                throw new LogicException('This lease has already ended.');
            }

            if ($locked->status === LeaseStatus::Upcoming) {
                throw new LogicException('Cancel an upcoming lease instead of ending it.');
            }

            if ($day === null && $locked->terminated_on === null) {
                throw new LogicException('This lease has no last day to undo.');
            }

            if ($day !== null && $locked->terminated_on !== null && $day < $today) {
                throw new InvalidArgumentException('A new last day cannot be in the past.');
            }

            $newLastDay = $day ?? $locked->ends_on->toDateString();
            $overlaps = Lease::query()
                ->where('unit_id', $locked->unit_id)
                ->whereKeyNot($locked->id)
                ->where('starts_on', '<=', $newLastDay)
                ->whereRaw('coalesce(terminated_on, ends_on) >= ?', [$locked->starts_on->toDateString()])
                ->whereRaw('coalesce(terminated_on, ends_on) >= starts_on')
                ->exists();

            if ($overlaps) {
                throw new LeaseOverlapException;
            }

            $locked->forceFill(['terminated_on' => $day]);

            if ($day !== null && $day < $today) {
                $locked->forceFill(['status' => LeaseStatus::Ended, 'ended_at' => now()]);
            }

            $locked->save();
        });

        $lease->refresh();
    }
}
```

Replace the `handle()` body of `app/Modules/Tenancy/Console/SyncLeaseStatuses.php`'s ended query so a last day counts like `ends_on`:

```php
        $ended = Lease::query()
            ->whereIn('status', [LeaseStatus::Active->value, LeaseStatus::Upcoming->value])
            ->whereRaw('coalesce(terminated_on, ends_on) < ?', [$today])
            ->update(['status' => LeaseStatus::Ended->value, 'ended_at' => now()]);
```

Replace `app/Modules/Tenancy/Actions/CreateLease.php`:

```php
<?php

namespace App\Modules\Tenancy\Actions;

use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Enums\BillingStart;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Events\LeaseCreated;
use App\Modules\Tenancy\Exceptions\BillingStartNotAllowedException;
use App\Modules\Tenancy\Exceptions\LeaseOverlapException;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\BusinessDate;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

final class CreateLease
{
    /**
     * @param  BillingStart  $billingStart  LeaseStart bills every period; CurrentPeriod starts at the period containing
     *                                      today; NextPeriod (tenant paid the current period) at the first start after
     *                                      today. Upcoming leases only allow LeaseStart.
     */
    public function handle(
        Unit $unit,
        Tenant $tenant,
        CarbonImmutable $startsOn,
        CarbonImmutable $endsOn,
        LeasePeriod $period,
        Money $rent,
        BillingStart $billingStart = BillingStart::LeaseStart,
    ): Lease {
        if ($unit->landlord_id !== $tenant->landlord_id) {
            throw new InvalidArgumentException('Unit and tenant belong to different landlords.');
        }

        return DB::transaction(function () use ($unit, $tenant, $startsOn, $endsOn, $period, $rent, $billingStart) {
            // Serialize lease creation per unit.
            Unit::query()->whereKey($unit->id)->lockForUpdate()->firstOrFail();

            $today = BusinessDate::today();

            // End leases the sync job has not yet closed, so renewals can start today.
            Lease::query()
                ->where('unit_id', $unit->id)
                ->whereIn('status', [LeaseStatus::Active->value, LeaseStatus::Upcoming->value])
                ->whereRaw('coalesce(terminated_on, ends_on) < ?', [$today->toDateString()])
                ->update(['status' => LeaseStatus::Ended->value, 'ended_at' => now()]);

            // Every lease (ended ones too) occupies the unit from starts_on to its inclusive last day; cancelled
            // (zero-length, last day before start) leases occupy nothing.
            $overlaps = Lease::query()
                ->where('unit_id', $unit->id)
                ->where('starts_on', '<=', $endsOn->toDateString())
                ->whereRaw('coalesce(terminated_on, ends_on) >= ?', [$startsOn->toDateString()])
                ->whereRaw('coalesce(terminated_on, ends_on) >= starts_on')
                ->exists();

            if ($overlaps) {
                throw new LeaseOverlapException;
            }

            $status = LeaseStatus::forDates($startsOn, $endsOn, $today);
            if ($billingStart !== BillingStart::LeaseStart && $startsOn->toDateString() > $today->toDateString()) {
                throw new BillingStartNotAllowedException;
            }

            $billingStartsOn = match ($billingStart) {
                BillingStart::LeaseStart => $startsOn,
                BillingStart::CurrentPeriod => $period->currentStart($startsOn, $today),
                BillingStart::NextPeriod => $period->firstStartAfter($startsOn, $today),
            };

            if (! $period->isPeriodStart($startsOn, $billingStartsOn)) {
                throw new LogicException('Billing must start on a period boundary.');
            }

            $lease = new Lease([
                'starts_on' => $startsOn,
                'ends_on' => $endsOn,
                'period' => $period,
                'rent' => $rent,
            ]);
            $lease->forceFill([
                'landlord_id' => $unit->landlord_id,
                'unit_id' => $unit->id,
                'tenant_id' => $tenant->id,
                'status' => $status,
                'billing_starts_on' => $billingStartsOn,
            ]);
            if ($status === LeaseStatus::Ended) {
                $lease->forceFill(['ended_at' => now()]);
            }
            $lease->save();

            LeaseCreated::dispatch($lease);

            return $lease;
        });
    }
}
```

- [ ] **Step 6: Requests and controllers**

Create `app/Modules/Tenancy/Http/Requests/EndLeaseRequest.php`:

```php
<?php

namespace App\Modules\Tenancy\Http\Requests;

use App\Modules\Tenancy\Models\Lease;
use App\Support\BusinessDate;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use LogicException;

class EndLeaseRequest extends FormRequest
{
    public function authorize(): bool
    {
        $lease = $this->route('lease');

        return $lease instanceof Lease && Gate::allows('update', $lease);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $lease = $this->routeLease();

        return [
            'terminated_on' => [
                'nullable', 'date_format:Y-m-d',
                'after_or_equal:'.$lease->starts_on->toDateString(),
                'before_or_equal:'.$lease->ends_on->toDateString(),
            ],
            'undo' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'terminated_on.after_or_equal' => 'The last day cannot be before the lease starts.',
            'terminated_on.before_or_equal' => 'The last day cannot be after the lease ends.',
        ];
    }

    /**
     * The submitted last day, today clamped into the lease term when none is sent, or null for "Undo end".
     */
    public function lastDay(): ?CarbonImmutable
    {
        if ($this->boolean('undo')) {
            return null;
        }

        $value = $this->validated('terminated_on');

        return is_string($value)
            ? CarbonImmutable::parse($value)
            : $this->routeLease()->clampToTerm(BusinessDate::today());
    }

    private function routeLease(): Lease
    {
        $lease = $this->route('lease');

        if (! $lease instanceof Lease) {
            throw new LogicException('EndLeaseRequest needs a {lease} route parameter.');
        }

        return $lease;
    }
}
```

In `app/Modules/Tenancy/Http/Requests/LeaseRequest.php` add `use App\Modules\Tenancy\Enums\BillingStart;`, `use App\Support\BusinessDate;` and `use Closure;`, add to `rules()`:

```php
            // Leases that already started must say whether the current period is billed (no default).
            'billing_start' => [
                Rule::requiredIf(fn () => is_string($this->input('starts_on')) && $this->input('starts_on') <= BusinessDate::today()->toDateString()),
                'nullable', Rule::enum(BillingStart::class),
                function (string $attribute, mixed $value, Closure $fail): void {
                    $startsOn = $this->input('starts_on');

                    if (is_string($startsOn) && $startsOn > BusinessDate::today()->toDateString() && $value !== BillingStart::LeaseStart->value) {
                        $fail('A lease that has not started yet is billed from its start.');
                    }
                },
            ],
```

and add a `messages()` method:

```php
    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['billing_start.required' => 'Choose which rent periods to bill.'];
    }
```

In `app/Modules/Tenancy/Http/Controllers/LeaseController.php`:
- add `use App\Modules\Tenancy\Http\Requests\EndLeaseRequest;`, `use App\Modules\Tenancy\Enums\BillingStart;`, `use App\Modules\Tenancy\Exceptions\BillingStartNotAllowedException;`, `use App\Modules\Tenancy\Exceptions\PeriodOutOfRangeException;` and `use App\Support\BusinessDate;`
- in `create()` add `'billingStarts' => BillingStart::options(),` and `'today' => BusinessDate::today()->toDateString(),` to the Inertia props
- in `store()` replace the `try { ... } catch (LeaseOverlapException ...)` block so it passes the choice (only an upcoming lease may omit it, meaning `lease_start`) and maps the dedicated exceptions to their own fields instead of a 500:

```php
        try {
            $lease = $createLease->handle(
                $unit,
                $tenant,
                CarbonImmutable::parse($data['starts_on']),
                CarbonImmutable::parse($data['ends_on']),
                LeasePeriod::from($data['period']),
                Money::fromDecimal($data['rent'], $landlord->currency),
                $request->enum('billing_start', BillingStart::class) ?? BillingStart::LeaseStart,
            );
        } catch (LeaseOverlapException $e) {
            return back()->withErrors(['starts_on' => $e->getMessage()])->withInput();
        } catch (BillingStartNotAllowedException $e) {
            return back()->withErrors(['billing_start' => $e->getMessage()])->withInput();
        } catch (PeriodOutOfRangeException $e) {
            return back()->withErrors(['ends_on' => $e->getMessage()])->withInput();
        }
```

```php
        $this->audit->record($this->user($request), 'lease.created', $lease, after: [
            'unit_id' => $unit->id,
            'tenant_id' => $tenant->id,
            'starts_on' => $lease->starts_on->toDateString(),
            'ends_on' => $lease->ends_on->toDateString(),
            'billing_starts_on' => $lease->billing_starts_on->toDateString(),
            'period' => $lease->period->value,
            'rent_amount' => $lease->rent->amount,
            'currency' => $lease->rent->currency,
        ]);
```

- add `use App\Modules\Tenancy\Enums\LeaseStatus;` if missing, and replace `end()`:

```php
    public function end(EndLeaseRequest $request, Lease $lease, EndLease $endLease): RedirectResponse
    {
        Gate::authorize('update', $lease);

        $firstLastDay = $lease->terminated_on === null;
        $before = ['status' => $lease->status->value, 'terminated_on' => $lease->terminated_on?->toDateString()];

        try {
            $endLease->handle($lease, $request->lastDay());
        } catch (LeaseOverlapException $e) {
            return back()->withErrors(['lease' => $e->getMessage()]);
        } catch (LogicException $e) {
            return back()->withErrors(['lease' => $e->getMessage()]);
        }

        $after = ['status' => $lease->status->value, 'terminated_on' => $lease->terminated_on?->toDateString()];

        if ($firstLastDay) {
            $this->audit->record($this->user($request), 'lease.ended', $lease, ['status' => $before['status']], $after);
        } else {
            $this->audit->record($this->user($request), 'lease.last_day_changed', $lease, $before, $after);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => match (true) {
            $lease->terminated_on === null => 'Last day removed. The lease runs to its end date.',
            $lease->status === LeaseStatus::Ended => 'Lease ended.',
            default => "Last day set. The lease ends after {$lease->terminated_on?->toDateString()}.",
        }]);

        return back();
    }
```

(`InvalidArgumentException` extends `LogicException`, so an out-of-term or past date lands in `errors.lease`.)

In `app/Modules/Tenancy/Http/Controllers/TenantController.php` add `use App\Support\BusinessDate;` and extend the `show()` lease row map:

```php
                ->map(fn (Lease $lease) => [
                    'id' => $lease->id,
                    'unit_label' => $lease->unit->label,
                    'property_name' => $lease->unit->property->name,
                    'starts_on' => $lease->starts_on->toDateString(),
                    'ends_on' => $lease->ends_on->toDateString(),
                    'terminated_on' => $lease->terminated_on?->toDateString(),
                    'default_last_day' => ($lease->terminated_on ?? $lease->clampToTerm(BusinessDate::today()))->toDateString(),
                    'min_last_day' => BusinessDate::today()->toDateString(),
                    'period_label' => $lease->period->label(),
                    'rent' => $lease->rent,
                    'status' => $lease->status->value,
                    'status_label' => $lease->status->label(),
                    'can_end' => $lease->status === LeaseStatus::Active && $lease->terminated_on === null,
                    'can_change_last_day' => $lease->status === LeaseStatus::Active && $lease->terminated_on !== null,
                    'can_manage' => Gate::allows('update', $lease),
                ]),
```

Use the last day where the app shows when a tenancy ends:
- `app/Modules/Tenancy/Queries/LandlordOverview.php`, `ending_soon`: replace `->whereBetween('leases.ends_on', [...])` with `->whereRaw('coalesce(leases.terminated_on, leases.ends_on) between ? and ?', [$today->toDateString(), $today->addDays(self::ENDING_SOON_DAYS)->toDateString()])`, replace `->orderBy('leases.ends_on')` with `->orderByRaw('coalesce(leases.terminated_on, leases.ends_on)')`, and map `'ends_on' => $lease->lastDay()->toDateString()`.
- `app/Modules/Tenancy/Http/Controllers/MyHomesController.php`: map `'ends_on' => $lease->lastDay()->toDateString()`.

- [ ] **Step 7: Run backend tests**

Run: `php artisan test --env=testing tests/Feature/Tenancy`
Expected: PASS.

- [ ] **Step 8: Frontend**

In `resources/js/types/portfolio.ts` extend `LeaseRow`:

```ts
export type LeaseRow = {
    id: number;
    unit_label: string;
    property_name: string;
    starts_on: string;
    ends_on: string;
    terminated_on: string | null;
    default_last_day: string;
    min_last_day: string;
    period_label: string;
    rent: Money;
    status: 'upcoming' | 'active' | 'ended';
    status_label: string;
    can_end: boolean;
    can_change_last_day: boolean;
    can_manage: boolean;
};
```

Replace `resources/js/components/confirm-action.tsx`:

```tsx
import { Form } from '@inertiajs/react';
import { useState } from 'react';
import type { ReactNode } from 'react';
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

type Props = {
    form: {
        action: string;
        method: 'get' | 'post' | 'put' | 'patch' | 'delete';
    };
    triggerLabel: string;
    title: string;
    description: string;
    confirmLabel: string;
    variant?: 'default' | 'destructive' | 'outline';
    confirmVariant?: 'default' | 'destructive' | 'outline';
    triggerSize?: 'default' | 'sm';
    testId?: string;
    /** Extra form fields (e.g. a date or a reason) submitted with the confirmation. */
    children?: ReactNode;
};

export default function ConfirmAction({
    form,
    triggerLabel,
    title,
    description,
    confirmLabel,
    variant = 'destructive',
    confirmVariant = 'destructive',
    triggerSize = 'default',
    testId,
    children,
}: Props) {
    const [open, setOpen] = useState(false);

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button
                    type="button"
                    variant={variant}
                    size={triggerSize}
                    data-test={testId}
                >
                    {triggerLabel}
                </Button>
            </DialogTrigger>
            <DialogContent>
                <DialogTitle>{title}</DialogTitle>
                <DialogDescription>{description}</DialogDescription>
                <Form
                    {...form}
                    options={{ preserveScroll: true }}
                    onFinish={() => setOpen(false)}
                >
                    {({ processing }) => (
                        <>
                            {children}
                            <DialogFooter className="gap-2">
                                <DialogClose asChild>
                                    <Button type="button" variant="secondary">
                                        Cancel
                                    </Button>
                                </DialogClose>
                                <Button
                                    type="submit"
                                    variant={confirmVariant}
                                    disabled={processing}
                                    data-test={
                                        testId ? `${testId}-confirm` : undefined
                                    }
                                >
                                    {confirmLabel}
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}
```

In `resources/js/pages/tenants/show.tsx`:
- add imports `import { Input } from '@/components/ui/input';` and `import { Label } from '@/components/ui/label';`
- replace `<InputError message={errors.lease} />` with `<InputError message={errors.lease ?? errors.terminated_on} />`
- replace the period cell `{lease.starts_on} to {lease.ends_on}` with:

```tsx
                                        <td className="py-2">
                                            {lease.starts_on} to {lease.ends_on}
                                            {lease.terminated_on && (
                                                <div className="text-muted-foreground">
                                                    Last day{' '}
                                                    {lease.terminated_on}
                                                </div>
                                            )}
                                        </td>
```

- replace the `ConfirmAction` for ending a lease with:

```tsx
                                                    <ConfirmAction
                                                        form={end.form(
                                                            lease.id,
                                                        )}
                                                        triggerLabel="End lease"
                                                        triggerSize="sm"
                                                        variant="outline"
                                                        title="End this lease?"
                                                        description={`Ends ${tenant.name}'s lease on ${lease.unit_label} (${lease.property_name}). No new invoices for periods starting after the last day. Invoices already issued stay; void them on the lease page if needed.`}
                                                        confirmLabel="End lease"
                                                        testId={`end-lease-${lease.id}`}
                                                    >
                                                        <div className="grid gap-2 py-2">
                                                            <Label
                                                                htmlFor={`terminated_on-${lease.id}`}
                                                            >
                                                                Tenant's last
                                                                day
                                                            </Label>
                                                            <Input
                                                                id={`terminated_on-${lease.id}`}
                                                                name="terminated_on"
                                                                type="date"
                                                                required
                                                                defaultValue={
                                                                    lease.default_last_day
                                                                }
                                                                min={
                                                                    lease.starts_on
                                                                }
                                                                max={
                                                                    lease.ends_on
                                                                }
                                                            />
                                                        </div>
                                                    </ConfirmAction>
```

- right after that `{lease.can_end && lease.can_manage && (...)}` block (same table cell), add the change and undo actions for an active lease that already has a last day (upcoming leases show neither; they are cancelled from the lease page, Task 13):

```tsx
                                            {lease.can_change_last_day &&
                                                lease.can_manage && (
                                                    <div className="flex justify-end gap-2">
                                                        <ConfirmAction
                                                            form={end.form(
                                                                lease.id,
                                                            )}
                                                            triggerLabel="Change last day"
                                                            triggerSize="sm"
                                                            variant="outline"
                                                            confirmVariant="default"
                                                            title="Change the last day?"
                                                            description="No new invoices for periods starting after the last day. Invoices already issued stay; void them on the lease page if needed."
                                                            confirmLabel="Save last day"
                                                            testId={`change-last-day-${lease.id}`}
                                                        >
                                                            <div className="grid gap-2 py-2">
                                                                <Label
                                                                    htmlFor={`new_terminated_on-${lease.id}`}
                                                                >
                                                                    Tenant's
                                                                    last day
                                                                </Label>
                                                                <Input
                                                                    id={`new_terminated_on-${lease.id}`}
                                                                    name="terminated_on"
                                                                    type="date"
                                                                    required
                                                                    defaultValue={
                                                                        lease.default_last_day
                                                                    }
                                                                    min={
                                                                        lease.min_last_day
                                                                    }
                                                                    max={
                                                                        lease.ends_on
                                                                    }
                                                                />
                                                            </div>
                                                        </ConfirmAction>
                                                        <ConfirmAction
                                                            form={end.form(
                                                                lease.id,
                                                            )}
                                                            triggerLabel="Undo end"
                                                            triggerSize="sm"
                                                            variant="outline"
                                                            confirmVariant="default"
                                                            title="Undo the end of this lease?"
                                                            description={`The lease runs to ${lease.ends_on} again and periods up to then are billed as usual.`}
                                                            confirmLabel="Undo end"
                                                            testId={`undo-end-${lease.id}`}
                                                        >
                                                            <input
                                                                type="hidden"
                                                                name="undo"
                                                                value="1"
                                                            />
                                                        </ConfirmAction>
                                                    </div>
                                                )}
```

In `resources/js/pages/leases/create.tsx`:
- add `import { useState } from 'react';`, add `billingStarts: Option[];` and `today: string;` to `Props`, and destructure both
- at the top of the component add `const [startsOn, setStartsOn] = useState('');` and `const started = startsOn !== '' && startsOn <= today;`
- make the `starts_on` input controlled: add `value={startsOn}` and `onChange={(event) => setStartsOn(event.target.value)}`
- add, between the rent/period grid and the submit button (hidden for upcoming leases, which the server bills from their start):

```tsx
                            {started && (
                                <fieldset className="grid gap-2">
                                    <legend className="mb-2 text-sm font-medium">
                                        Billing
                                    </legend>
                                    {billingStarts.map((option) => (
                                        <label
                                            key={option.value}
                                            className="flex items-center gap-2 text-sm"
                                        >
                                            <input
                                                type="radio"
                                                name="billing_start"
                                                value={option.value}
                                                required
                                            />
                                            {option.label}
                                        </label>
                                    ))}
                                    <p className="text-sm text-muted-foreground">
                                        This lease has already started. Choose
                                        whether its current period is billed;
                                        rent is due at the start of each period.
                                    </p>
                                </fieldset>
                            )}
                            <InputError message={errors.billing_start} />
```

- [ ] **Step 9: Regenerate routes and check the frontend**

```bash
php artisan wayfinder:generate --with-form
npx tsc --noEmit
npx vp check resources/js/components/confirm-action.tsx resources/js/pages/tenants/show.tsx resources/js/pages/leases/create.tsx resources/js/types/portfolio.ts
```

Expected: no errors.

- [ ] **Step 10: Full suite, lint, analyse, commit**

```bash
php artisan test --env=testing
vendor/bin/pint --dirty
vendor/bin/phpstan analyse --memory-limit=1G
git add app/Modules/Tenancy database/migrations/2026_12_08_000010_add_billing_dates_to_leases_table.php database/factories/LeaseFactory.php resources/js tests/Feature/Tenancy
git commit -m "feat(tenancy): lease last day, billing start date, overlap includes ended leases"
```

---

### Task 4: Billing core (schedule, invoices, generation job)

**Files:**
- Create: `database/migrations/2026_12_08_000012_create_billing_tables.php`, `app/Modules/Billing/BillingServiceProvider.php`, `app/Modules/Billing/Enums/{InvoiceKind,InvoiceStatus,InvoiceLineType}.php`, `app/Modules/Billing/Models/{ChargeTemplate,Invoice,InvoiceLine}.php`, `app/Modules/Billing/Data/InvoiceLineData.php`, `app/Modules/Billing/Schedule/{BillingPeriod,LeaseSchedule}.php`, `app/Modules/Billing/Accounting/LeaseAccounts.php`, `app/Modules/Billing/Actions/{IssueInvoice,GenerateInvoices}.php`, `app/Modules/Billing/Events/InvoicesIssued.php`, `app/Modules/Billing/Listeners/GenerateInvoicesForNewLease.php`, `app/Modules/Billing/Console/GenerateInvoicesCommand.php`, `tests/Concerns/AssertsLedgerInvariants.php`, `tests/Feature/Billing/LeaseScheduleTest.php`, `tests/Feature/Billing/GenerateInvoicesTest.php`
- Modify: `bootstrap/providers.php`, `routes/console.php`, `tests/Feature/ModuleBoundaryTest.php`
- Test: `tests/Feature/Billing`, `tests/Feature/ModuleBoundaryTest.php`

**Interfaces:**
- Consumes: `Lease` (`starts_on`, `ends_on`, `terminated_on`, `billing_starts_on`, `period->months()`, `rent`), `LeaseCreated`, `Landlord::$invoice_lead_days`, `PostJournal`, `JournalLine`, `LedgerAccounts`, `Balances`, `AccountKind`, `BusinessDate`.
- Produces:
  - `enum InvoiceKind: string { Period='period'; OneOff='one_off' }`
  - `enum InvoiceStatus: string { Open='open'; PartiallyPaid='partially_paid'; Paid='paid'; Void='void'; label(): string }`
  - `enum InvoiceLineType: string { Rent='rent'; Dues='dues'; LateFee='late_fee'; OneOff='one_off'; label(): string; static orderSql(string $column): string }`
  - `ChargeTemplate` (`landlord_id`, `lease_id`, `name`, `amount: Money`, `active: bool`, `lease()`), `ChargeTemplate::newFor(Lease, string $name, Money $amount): ChargeTemplate`
  - `Invoice` (`landlord_id`, `lease_id`, `kind`, `period_start`, `period_end`, `due_on`, `status`, `total: Money`, `paid_amount: Money`, `issued_at`, `voided_at`, `voided_by_user_id`, `lease()`, `lines()` in allocation order, `outstanding(): Money`, `syncPaid(): void`)
  - `InvoiceLine` (`invoice_id`, `type`, `name`, `amount: Money`, `paid_amount: Money`, `charge_template_id`, `invoice()`)
  - `final readonly class InvoiceLineData(InvoiceLineType $type, string $name, Money $amount, ?int $chargeTemplateId = null)`
  - `final readonly class BillingPeriod(CarbonImmutable $start, CarbonImmutable $end)`; `LeaseSchedule::periods(Lease): list<BillingPeriod>`
  - `LeaseAccounts::OWNER_LEASE = 'lease'`, `OWNER_LANDLORD = 'landlord'`, `receivable(Lease): LedgerAccount`, `payable(Lease): LedgerAccount`, `receivableBalance(Lease): Money`
  - `IssueInvoice::handle(Lease, InvoiceKind, ?BillingPeriod, CarbonImmutable $dueOn, list<InvoiceLineData>): Invoice` (posts Dr receivable / Cr payable)
  - `GenerateInvoices::handle(Lease, ?CarbonImmutable $today = null): list<Invoice>`; dispatches `InvoicesIssued` once when it issued any
  - `App\Modules\Billing\Events\InvoicesIssued { public readonly int $leaseId }`
  - Artisan `invoices:generate`, scheduled daily 00:10 `Africa/Lagos`
  - Test trait `Tests\Concerns\AssertsLedgerInvariants::assertEveryJournalBalances()`

- [ ] **Step 1: Write the failing tests**

Create `tests/Concerns/AssertsLedgerInvariants.php`:

```php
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
```

Create `tests/Feature/Billing/LeaseScheduleTest.php`:

```php
<?php

namespace Tests\Feature\Billing;

use App\Modules\Billing\Schedule\BillingPeriod;
use App\Modules\Billing\Schedule\LeaseSchedule;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Money;
use Tests\TestCase;

class LeaseScheduleTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    private function lease(string $startsOn, string $endsOn, LeasePeriod $period, array $attributes = []): Lease
    {
        return (new Lease)->forceFill(array_merge([
            'starts_on' => $startsOn,
            'ends_on' => $endsOn,
            'period' => $period,
            'rent' => Money::of(100000, 'NGN'),
            'billing_starts_on' => $startsOn,
        ], $attributes));
    }

    /**
     * @return list<array{string, string}>
     */
    private function periods(Lease $lease): array
    {
        return array_map(
            fn (BillingPeriod $period) => [$period->start->toDateString(), $period->end->toDateString()],
            app(LeaseSchedule::class)->periods($lease),
        );
    }

    public function test_annual_lease_is_one_period(): void
    {
        $this->assertSame([['2027-01-01', '2027-12-31']], $this->periods($this->lease('2027-01-01', '2027-12-31', LeasePeriod::Annual)));
    }

    public function test_month_end_start_does_not_drift_and_last_period_is_cut_at_ends_on(): void
    {
        $periods = $this->periods($this->lease('2027-01-31', '2027-06-30', LeasePeriod::Monthly));

        $this->assertSame(['2027-01-31', '2027-02-27'], $periods[0]);
        $this->assertSame(['2027-02-28', '2027-03-30'], $periods[1]);
        $this->assertSame(['2027-03-31', '2027-04-29'], $periods[2]);
        $this->assertCount(6, $periods);
        $this->assertSame(['2027-06-30', '2027-06-30'], $periods[5]);
    }

    public function test_quarterly_and_biannual_periods(): void
    {
        $this->assertSame(
            [['2027-01-01', '2027-03-31'], ['2027-04-01', '2027-06-30'], ['2027-07-01', '2027-08-15']],
            $this->periods($this->lease('2027-01-01', '2027-08-15', LeasePeriod::Quarterly)),
        );

        $biannual = $this->periods($this->lease('2027-01-01', '2028-12-31', LeasePeriod::Biannual));
        $this->assertCount(4, $biannual);
        $this->assertSame(['2027-07-01', '2027-12-31'], $biannual[1]);
    }

    public function test_no_period_starts_after_the_inclusive_last_day(): void
    {
        $this->assertCount(2, $this->periods($this->lease('2027-01-01', '2027-12-31', LeasePeriod::Monthly, ['terminated_on' => '2027-02-28'])));
        // A period starting on the last day is billed (inclusive last day, no proration).
        $this->assertCount(3, $this->periods($this->lease('2027-01-01', '2027-12-31', LeasePeriod::Monthly, ['terminated_on' => '2027-03-01'])));
        // Cancelled lease: last day before the start, nothing billed.
        $this->assertSame([], $this->periods($this->lease('2027-01-01', '2027-12-31', LeasePeriod::Monthly, ['terminated_on' => '2026-12-31'])));
    }

    public function test_periods_that_start_before_billing_starts_are_skipped(): void
    {
        $periods = $this->periods($this->lease('2027-01-01', '2027-12-31', LeasePeriod::Monthly, ['billing_starts_on' => '2027-03-01']));

        $this->assertCount(10, $periods);
        $this->assertSame(['2027-03-01', '2027-03-31'], $periods[0]);
        $this->assertSame([], $this->periods($this->lease('2027-01-01', '2027-12-31', LeasePeriod::Annual, ['billing_starts_on' => '2028-01-01'])));
    }
}
```

Create `tests/Feature/Billing/GenerateInvoicesTest.php`:

```php
<?php

namespace Tests\Feature\Billing;

use App\Modules\Billing\Accounting\LeaseAccounts;
use App\Modules\Billing\Actions\GenerateInvoices;
use App\Modules\Billing\Actions\IssueInvoice;
use App\Modules\Billing\Data\InvoiceLineData;
use App\Modules\Billing\Enums\InvoiceKind;
use App\Modules\Billing\Enums\InvoiceLineType;
use App\Modules\Billing\Enums\InvoiceStatus;
use App\Modules\Billing\Events\InvoicesIssued;
use App\Modules\Billing\Models\ChargeTemplate;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Schedule\BillingPeriod;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\AssertsLedgerInvariants;
use Tests\Concerns\CreatesLandlords;
use Tests\TestCase;

class GenerateInvoicesTest extends TestCase
{
    use AssertsLedgerInvariants, CreatesLandlords, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-15 10:00:00', 'Africa/Lagos'));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function lease(array $attributes = [], int $leadDays = 30): Lease
    {
        $landlord = $this->createLandlord();
        $landlord->forceFill(['invoice_lead_days' => $leadDays])->save();
        $unit = Unit::factory()->for(Property::factory()->for($landlord))->create();

        return Lease::factory()->for($unit)->for(Tenant::factory()->for($landlord))->create($attributes);
    }

    /**
     * @return list<Invoice>
     */
    private function generate(Lease $lease): array
    {
        return app(GenerateInvoices::class)->handle($lease->fresh() ?? $lease);
    }

    public function test_annual_lease_gets_one_rent_invoice_posted_to_the_ledger(): void
    {
        $lease = $this->lease();

        $issued = $this->generate($lease);

        $this->assertCount(1, $issued);
        $invoice = Invoice::query()->with('lines')->firstOrFail();
        $this->assertSame(InvoiceKind::Period, $invoice->kind);
        $this->assertSame(InvoiceStatus::Open, $invoice->status);
        $this->assertSame('2027-01-01', $invoice->period_start?->toDateString());
        $this->assertSame('2027-12-31', $invoice->period_end?->toDateString());
        $this->assertSame('2027-01-01', $invoice->due_on->toDateString());
        $this->assertSame(120000000, $invoice->total->amount);
        $this->assertTrue($invoice->paid_amount->isZero());
        $this->assertSame($lease->landlord_id, $invoice->landlord_id);
        $this->assertCount(1, $invoice->lines);
        $this->assertSame(InvoiceLineType::Rent, $invoice->lines[0]->type);
        $this->assertSame(120000000, app(LeaseAccounts::class)->receivableBalance($lease)->amount);
        $journal = Journal::query()->firstOrFail();
        $this->assertSame($invoice->getMorphClass(), $journal->reference_type);
        $this->assertSame($invoice->id, $journal->reference_id);
        $this->assertEveryJournalBalances();
    }

    public function test_generation_is_idempotent(): void
    {
        $lease = $this->lease(['period' => LeasePeriod::Monthly]);

        $first = $this->generate($lease);
        $second = $this->generate($lease);

        $this->assertCount(2, $first);
        $this->assertSame([], $second);
        $this->assertSame(2, Invoice::count());
        $this->assertSame(2, Journal::count());
    }

    public function test_lead_days_decide_how_far_ahead_invoices_are_issued(): void
    {
        $lease = $this->lease(['period' => LeasePeriod::Monthly], leadDays: 30);
        $this->generate($lease);
        $this->assertSame(['2027-01-01', '2027-02-01'], Invoice::query()->orderBy('period_start')->get()->map(fn (Invoice $i) => $i->period_start?->toDateString())->all());

        $this->travelTo(Carbon::parse('2027-01-30 00:15:00', 'Africa/Lagos'));
        $this->generate($lease);
        $this->assertSame(3, Invoice::count());

        $zeroLead = $this->lease(['period' => LeasePeriod::Monthly], leadDays: 0);
        $this->generate($zeroLead);
        $this->assertSame(1, Invoice::where('lease_id', $zeroLead->id)->count());
    }

    public function test_active_dues_templates_are_added_to_each_period_invoice(): void
    {
        $lease = $this->lease(['period' => LeasePeriod::Monthly, 'rent' => Money::of(10000000, 'NGN')], leadDays: 0);
        $dues = ChargeTemplate::newFor($lease, 'Service charge', Money::of(500000, 'NGN'));
        $old = ChargeTemplate::newFor($lease, 'Old levy', Money::of(100, 'NGN'));
        $old->forceFill(['active' => false])->save();

        $this->generate($lease);

        $invoice = Invoice::query()->with('lines')->firstOrFail();
        $this->assertSame(10500000, $invoice->total->amount);
        $this->assertSame([InvoiceLineType::Rent, InvoiceLineType::Dues], $invoice->lines->map(fn ($line) => $line->type)->all());
        $this->assertSame('Service charge', $invoice->lines[1]->name);
        $this->assertSame($dues->id, $invoice->lines[1]->charge_template_id);
        $this->assertEveryJournalBalances();
    }

    public function test_no_invoice_for_a_period_starting_after_the_last_day(): void
    {
        $cut = $this->lease(['period' => LeasePeriod::Monthly, 'terminated_on' => '2027-01-31']);
        $this->generate($cut);
        $this->assertSame(1, Invoice::where('lease_id', $cut->id)->count());

        $later = $this->lease(['period' => LeasePeriod::Monthly, 'terminated_on' => '2027-02-01']);
        $this->generate($later);
        $this->assertSame(2, Invoice::where('lease_id', $later->id)->count());

        $short = $this->lease(['period' => LeasePeriod::Monthly, 'ends_on' => '2027-01-31'], leadDays: 365);
        $this->generate($short);
        $this->assertSame(1, Invoice::where('lease_id', $short->id)->count());
    }

    public function test_billing_start_skips_periods_that_start_before_it(): void
    {
        $lease = $this->lease([
            'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'billing_starts_on' => '2026-06-01',
            'period' => LeasePeriod::Monthly, 'status' => LeaseStatus::Ended,
        ]);

        $this->generate($lease);

        $starts = Invoice::query()->orderBy('period_start')->get()->map(fn (Invoice $i) => $i->period_start?->toDateString())->all();
        $this->assertCount(7, $starts);
        $this->assertSame('2026-06-01', $starts[0]);
    }

    public function test_creating_a_lease_issues_due_invoices_immediately(): void
    {
        $landlord = $this->createLandlord();
        $unitA = Unit::factory()->for(Property::factory()->for($landlord))->create();
        $unitB = Unit::factory()->for(Property::factory()->for($landlord))->create();
        $unitC = Unit::factory()->for(Property::factory()->for($landlord))->create();
        $tenant = Tenant::factory()->for($landlord)->create();
        $payload = fn (Unit $unit, array $extra = []) => array_merge([
            'unit_id' => $unit->id, 'tenant_id' => $tenant->id, 'starts_on' => '2026-11-01',
            'ends_on' => '2027-10-31', 'period' => 'monthly', 'rent' => '100,000',
        ], $extra);

        $this->actingAs($landlord->owner)->post(route('leases.store'), $payload($unitA, ['billing_start' => 'lease_start']))->assertSessionHasNoErrors();
        $this->actingAs($landlord->owner)->post(route('leases.store'), $payload($unitB, ['billing_start' => 'next_period']))->assertSessionHasNoErrors();
        $this->actingAs($landlord->owner)->post(route('leases.store'), $payload($unitC, ['billing_start' => 'current_period']))->assertSessionHasNoErrors();
        $this->actingAs($landlord->owner)->post(route('leases.store'), $payload($unitC))->assertSessionHasErrors('billing_start');

        $leaseA = Lease::where('unit_id', $unitA->id)->firstOrFail();
        $leaseB = Lease::where('unit_id', $unitB->id)->firstOrFail();
        $this->assertSame(4, Invoice::where('lease_id', $leaseA->id)->count());
        $this->assertSame(
            ['2027-02-01'],
            Invoice::where('lease_id', $leaseB->id)->orderBy('period_start')->get()->map(fn (Invoice $i) => $i->period_start?->toDateString())->all(),
        );
        // current_period: the period containing today is billed (due on its start, already past).
        $leaseC = Lease::where('unit_id', $unitC->id)->firstOrFail();
        $this->assertSame(
            ['2027-01-01', '2027-02-01'],
            Invoice::where('lease_id', $leaseC->id)->orderBy('period_start')->get()->map(fn (Invoice $i) => $i->period_start?->toDateString())->all(),
        );
    }

    public function test_invoices_issued_fires_once_per_run_that_issued_something(): void
    {
        Event::fake([InvoicesIssued::class]);
        $lease = $this->lease(['period' => LeasePeriod::Monthly]);

        $this->generate($lease);
        $this->generate($lease);

        Event::assertDispatchedTimes(InvoicesIssued::class, 1);
        Event::assertDispatched(InvoicesIssued::class, fn (InvoicesIssued $event) => $event->leaseId === $lease->id);
    }

    public function test_database_allows_one_invoice_per_lease_period(): void
    {
        $lease = $this->lease();
        $this->generate($lease);

        $this->expectException(QueryException::class);

        app(IssueInvoice::class)->handle(
            $lease,
            InvoiceKind::Period,
            new BillingPeriod(CarbonImmutable::parse('2027-01-01'), CarbonImmutable::parse('2027-12-31')),
            CarbonImmutable::parse('2027-01-01'),
            [new InvoiceLineData(InvoiceLineType::Rent, 'Rent', Money::of(1, 'NGN'))],
        );
    }

    public function test_command_generates_for_active_and_upcoming_leases_only(): void
    {
        $active = $this->lease();
        $upcoming = $this->lease(['starts_on' => '2027-02-01', 'ends_on' => '2028-01-31', 'status' => LeaseStatus::Upcoming]);
        $ended = $this->lease(['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'status' => LeaseStatus::Ended]);

        $this->artisan('invoices:generate')->assertSuccessful();

        $this->assertSame(1, Invoice::where('lease_id', $active->id)->count());
        $this->assertSame(1, Invoice::where('lease_id', $upcoming->id)->count());
        $this->assertSame(0, Invoice::where('lease_id', $ended->id)->count());
    }

    public function test_command_bills_a_lease_with_a_future_last_day_until_it_ends(): void
    {
        $lease = $this->lease(['period' => LeasePeriod::Monthly, 'terminated_on' => '2027-03-01'], leadDays: 30);

        $this->artisan('invoices:generate')->assertSuccessful();
        $this->assertSame(2, Invoice::where('lease_id', $lease->id)->count());

        // Mar 1 is the last day, so the March period is billed (inclusive), and nothing after it.
        $this->travelTo(Carbon::parse('2027-02-20 00:10:00', 'Africa/Lagos'));
        $this->artisan('invoices:generate')->assertSuccessful();
        $this->assertSame(3, Invoice::where('lease_id', $lease->id)->count());

        $this->travelTo(Carbon::parse('2027-03-02 00:05:00', 'Africa/Lagos'));
        $this->artisan('leases:sync-statuses')->assertSuccessful();
        $this->assertSame(LeaseStatus::Ended, $lease->fresh()?->status);
        $this->artisan('invoices:generate')->assertSuccessful();
        $this->assertSame(3, Invoice::where('lease_id', $lease->id)->count());
    }

    public function test_command_is_scheduled_after_the_status_sync(): void
    {
        $events = collect(app(Schedule::class)->events());
        $generate = $events->first(fn ($e) => str_contains((string) $e->command, 'invoices:generate'));
        $sync = $events->first(fn ($e) => str_contains((string) $e->command, 'leases:sync-statuses'));

        $this->assertNotNull($generate);
        $this->assertNotNull($sync);
        $this->assertSame('10 0 * * *', $generate->expression);
        $this->assertSame('5 0 * * *', $sync->expression);
        $this->assertSame('Africa/Lagos', $generate->timezone);
        $this->assertSame('Africa/Lagos', $sync->timezone);
    }
}
```

Add to `boundaries()` in `tests/Feature/ModuleBoundaryTest.php`:

```php
            'Billing does not import Payments' => ['Billing', ['App\\Modules\\Payments']],
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test --env=testing tests/Feature/Billing tests/Feature/ModuleBoundaryTest.php`
Expected: FAIL (Billing classes and tables missing).

- [ ] **Step 3: Migration**

Create `database/migrations/2026_12_08_000012_create_billing_tables.php`:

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
        Schema::create('charge_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('landlord_id')->constrained()->restrictOnDelete();
            $table->foreignId('lease_id')->constrained()->restrictOnDelete();
            $table->string('name', 100);
            $table->bigInteger('amount');
            $table->char('currency', 3);
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->index('lease_id');
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('landlord_id')->constrained()->restrictOnDelete();
            $table->foreignId('lease_id')->constrained()->restrictOnDelete();
            $table->string('kind', 10);
            $table->date('period_start')->nullable();
            $table->date('period_end')->nullable();
            $table->date('due_on');
            $table->string('status', 20);
            $table->bigInteger('total');
            $table->bigInteger('paid_amount')->default(0);
            $table->char('currency', 3);
            $table->timestamp('issued_at');
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->uuid('idempotency_key')->nullable();
            $table->timestamps();

            $table->index(['lease_id', 'status', 'due_on']);
            $table->index(['landlord_id', 'status']);
            // One-off charges submitted by users carry a key; a repeated key is the same charge (Task 8).
            $table->unique(['landlord_id', 'idempotency_key']);
        });

        Schema::create('invoice_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained()->restrictOnDelete();
            $table->string('type', 20);
            $table->string('name', 100);
            $table->bigInteger('amount');
            $table->bigInteger('paid_amount')->default(0);
            $table->char('currency', 3);
            $table->foreignId('charge_template_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index('invoice_id');
        });

        // One period invoice per lease period, void ones included so a voided period is never re-billed.
        DB::statement("CREATE UNIQUE INDEX invoices_one_per_lease_period ON invoices (lease_id, period_start) WHERE kind = 'period'");
        DB::statement('ALTER TABLE charge_templates ADD CONSTRAINT charge_templates_amount_positive CHECK (amount > 0)');
        DB::statement('ALTER TABLE invoices ADD CONSTRAINT invoices_total_positive CHECK (total > 0)');
        DB::statement('ALTER TABLE invoices ADD CONSTRAINT invoices_paid_within_total CHECK (paid_amount >= 0 AND paid_amount <= total)');
        DB::statement("ALTER TABLE invoices ADD CONSTRAINT invoices_period_dates CHECK ((kind = 'period') = (period_start IS NOT NULL AND period_end IS NOT NULL))");
        DB::statement('ALTER TABLE invoice_lines ADD CONSTRAINT invoice_lines_amount_positive CHECK (amount > 0)');
        DB::statement('ALTER TABLE invoice_lines ADD CONSTRAINT invoice_lines_paid_within_amount CHECK (paid_amount >= 0 AND paid_amount <= amount)');
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_lines');
        Schema::dropIfExists('invoices');
        Schema::dropIfExists('charge_templates');
    }
};
```

- [ ] **Step 4: Enums, data objects, models**

`app/Modules/Billing/Enums/InvoiceKind.php`:

```php
<?php

namespace App\Modules\Billing\Enums;

enum InvoiceKind: string
{
    case Period = 'period';
    case OneOff = 'one_off';
}
```

`app/Modules/Billing/Enums/InvoiceStatus.php`:

```php
<?php

namespace App\Modules\Billing\Enums;

enum InvoiceStatus: string
{
    case Open = 'open';
    case PartiallyPaid = 'partially_paid';
    case Paid = 'paid';
    case Void = 'void';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Unpaid',
            self::PartiallyPaid => 'Part paid',
            self::Paid => 'Paid',
            self::Void => 'Void',
        };
    }
}
```

`app/Modules/Billing/Enums/InvoiceLineType.php`:

```php
<?php

namespace App\Modules\Billing\Enums;

enum InvoiceLineType: string
{
    case Rent = 'rent';
    case Dues = 'dues';
    case LateFee = 'late_fee';
    case OneOff = 'one_off';

    public function label(): string
    {
        return match ($this) {
            self::Rent => 'Rent',
            self::Dues => 'Dues',
            self::LateFee => 'Late fee',
            self::OneOff => 'Charge',
        };
    }

    /**
     * SQL ordering lines in allocation order (rent, dues, late fee, one-off). $column is a trusted identifier.
     */
    public static function orderSql(string $column): string
    {
        return "case {$column} when 'rent' then 0 when 'dues' then 1 when 'late_fee' then 2 else 3 end";
    }
}
```

`app/Modules/Billing/Data/InvoiceLineData.php`:

```php
<?php

namespace App\Modules\Billing\Data;

use App\Modules\Billing\Enums\InvoiceLineType;
use App\Support\Money;

final readonly class InvoiceLineData
{
    public function __construct(
        public InvoiceLineType $type,
        public string $name,
        public Money $amount,
        public ?int $chargeTemplateId = null,
    ) {}
}
```

`app/Modules/Billing/Models/ChargeTemplate.php`:

```php
<?php

namespace App\Modules\Billing\Models;

use App\Modules\Tenancy\Models\Lease;
use App\Support\Casts\MoneyCast;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A recurring due billed once per lease period on the rent invoice. Rent itself always comes from the lease.
 *
 * @property int $id
 * @property int $landlord_id
 * @property int $lease_id
 * @property string $name
 * @property Money $amount
 * @property bool $active
 * @property-read Lease $lease
 */
class ChargeTemplate extends Model
{
    protected $fillable = ['name', 'amount', 'active'];

    protected function casts(): array
    {
        return [
            'amount' => MoneyCast::class.':amount,currency',
            'active' => 'boolean',
        ];
    }

    public static function newFor(Lease $lease, string $name, Money $amount): self
    {
        $template = new self(['name' => $name, 'amount' => $amount, 'active' => true]);
        $template->forceFill(['landlord_id' => $lease->landlord_id, 'lease_id' => $lease->id])->save();

        return $template;
    }

    /**
     * @return BelongsTo<Lease, $this>
     */
    public function lease(): BelongsTo
    {
        return $this->belongsTo(Lease::class);
    }
}
```

`app/Modules/Billing/Models/Invoice.php`:

```php
<?php

namespace App\Modules\Billing\Models;

use App\Modules\Billing\Enums\InvoiceKind;
use App\Modules\Billing\Enums\InvoiceLineType;
use App\Modules\Billing\Enums\InvoiceStatus;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Casts\MoneyCast;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $landlord_id
 * @property int $lease_id
 * @property InvoiceKind $kind
 * @property CarbonImmutable|null $period_start
 * @property CarbonImmutable|null $period_end
 * @property CarbonImmutable $due_on
 * @property InvoiceStatus $status
 * @property Money $total
 * @property Money $paid_amount
 * @property Carbon $issued_at
 * @property Carbon|null $voided_at
 * @property int|null $voided_by_user_id
 * @property string|null $idempotency_key
 * @property-read Lease $lease
 * @property-read Collection<int, InvoiceLine> $lines
 */
class Invoice extends Model
{
    protected function casts(): array
    {
        return [
            'kind' => InvoiceKind::class,
            'status' => InvoiceStatus::class,
            'period_start' => 'immutable_date',
            'period_end' => 'immutable_date',
            'due_on' => 'immutable_date',
            'total' => MoneyCast::class.':total,currency',
            'paid_amount' => MoneyCast::class.':paid_amount,currency',
            'issued_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Lease, $this>
     */
    public function lease(): BelongsTo
    {
        return $this->belongsTo(Lease::class);
    }

    /**
     * Lines in allocation order: rent, dues, late fee, one-off, then id.
     *
     * @return HasMany<InvoiceLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class)
            ->orderByRaw(InvoiceLineType::orderSql('invoice_lines.type'))
            ->orderBy('invoice_lines.id');
    }

    public function outstanding(): Money
    {
        return $this->total->subtract($this->paid_amount);
    }

    /**
     * Recompute paid_amount from the lines and the status from paid vs total. Void invoices are left alone.
     */
    public function syncPaid(): void
    {
        if ($this->status === InvoiceStatus::Void) {
            return;
        }

        $paid = (int) InvoiceLine::query()->where('invoice_id', $this->id)->sum('paid_amount');

        $this->paid_amount = Money::of($paid, $this->total->currency);
        $this->status = match (true) {
            $paid === 0 => InvoiceStatus::Open,
            $paid >= $this->total->amount => InvoiceStatus::Paid,
            default => InvoiceStatus::PartiallyPaid,
        };
        $this->save();
    }
}
```

`app/Modules/Billing/Models/InvoiceLine.php`:

```php
<?php

namespace App\Modules\Billing\Models;

use App\Modules\Billing\Enums\InvoiceLineType;
use App\Support\Casts\MoneyCast;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $invoice_id
 * @property InvoiceLineType $type
 * @property string $name
 * @property Money $amount
 * @property Money $paid_amount
 * @property int|null $charge_template_id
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
        ];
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

- [ ] **Step 5: Schedule and accounts**

`app/Modules/Billing/Schedule/BillingPeriod.php`:

```php
<?php

namespace App\Modules\Billing\Schedule;

use Carbon\CarbonImmutable;

final readonly class BillingPeriod
{
    public function __construct(
        public CarbonImmutable $start,
        public CarbonImmutable $end,
    ) {}
}
```

`app/Modules/Billing/Schedule/LeaseSchedule.php`:

```php
<?php

namespace App\Modules\Billing\Schedule;

use App\Modules\Tenancy\Models\Lease;

final class LeaseSchedule
{
    /** Defensive cap until lease date sanity limits land (100 years of monthly periods). */
    private const MAX_PERIODS = 1200;

    /**
     * Billable periods of the lease, in order. Period k starts at starts_on + k periods (computed from starts_on,
     * so month-end starts never drift) and ends the day before the next start, capped at ends_on. No period
     * starts after the tenant's inclusive last day (terminated_on, else ends_on); periods starting before
     * billing_starts_on (always a period boundary) are skipped.
     *
     * @return list<BillingPeriod>
     */
    public function periods(Lease $lease): array
    {
        $months = $lease->period->months();
        $lastDay = $lease->lastDay()->toDateString();
        $endsOn = $lease->ends_on->toDateString();
        $billingStartsOn = $lease->billing_starts_on->toDateString();
        $periods = [];

        for ($k = 0; $k < self::MAX_PERIODS; $k++) {
            $start = $lease->starts_on->addMonthsNoOverflow($k * $months);

            if ($start->toDateString() > $lastDay) {
                break;
            }

            $end = $lease->starts_on->addMonthsNoOverflow(($k + 1) * $months)->subDay();

            if ($end->toDateString() > $endsOn) {
                $end = $lease->ends_on;
            }

            if ($start->toDateString() < $billingStartsOn) {
                continue;
            }

            $periods[] = new BillingPeriod($start, $end);
        }

        return $periods;
    }
}
```

`app/Modules/Billing/Accounting/LeaseAccounts.php`:

```php
<?php

namespace App\Modules\Billing\Accounting;

use App\Modules\Ledger\Accounts\LedgerAccounts;
use App\Modules\Ledger\Enums\AccountKind;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Queries\Balances;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Money;

/**
 * Ledger accounts behind a lease: the tenant's receivable (one per lease) and the landlord's payable (one per
 * landlord). Owner types are plain strings so the Ledger module never knows about leases or landlords.
 */
final class LeaseAccounts
{
    public const OWNER_LEASE = 'lease';

    public const OWNER_LANDLORD = 'landlord';

    public function __construct(
        private readonly LedgerAccounts $accounts,
        private readonly Balances $balances,
    ) {}

    public function receivable(Lease $lease): LedgerAccount
    {
        return $this->accounts->resolve(self::OWNER_LEASE, $lease->id, AccountKind::TenantReceivable, $lease->rent->currency);
    }

    public function payable(Lease $lease): LedgerAccount
    {
        return $this->accounts->resolve(self::OWNER_LANDLORD, $lease->landlord_id, AccountKind::LandlordPayable, $lease->rent->currency);
    }

    /**
     * Positive: the tenant owes. Negative: the tenant has credit.
     */
    public function receivableBalance(Lease $lease): Money
    {
        return $this->balances->ofOwner(self::OWNER_LEASE, $lease->id, AccountKind::TenantReceivable, $lease->rent->currency);
    }
}
```

- [ ] **Step 6: Issue and generate**

`app/Modules/Billing/Actions/IssueInvoice.php`:

```php
<?php

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Accounting\LeaseAccounts;
use App\Modules\Billing\Data\InvoiceLineData;
use App\Modules\Billing\Enums\InvoiceKind;
use App\Modules\Billing\Enums\InvoiceStatus;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\InvoiceLine;
use App\Modules\Billing\Schedule\BillingPeriod;
use App\Modules\Ledger\Posting\JournalLine;
use App\Modules\Ledger\Posting\PostJournal;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Creates an invoice with its lines and posts Dr tenant receivable / Cr landlord payable for the total.
 * Callers that need idempotency (GenerateInvoices) or allocation (InvoicesIssued) handle those themselves.
 */
final class IssueInvoice
{
    public function __construct(
        private readonly PostJournal $post,
        private readonly LeaseAccounts $accounts,
    ) {}

    /**
     * @param  list<InvoiceLineData>  $lines
     */
    public function handle(Lease $lease, InvoiceKind $kind, ?BillingPeriod $period, CarbonImmutable $dueOn, array $lines): Invoice
    {
        if ($lines === []) {
            throw new InvalidArgumentException('An invoice needs at least one line.');
        }

        return DB::transaction(function () use ($lease, $kind, $period, $dueOn, $lines): Invoice {
            $currency = $lease->rent->currency;
            $total = Money::zero($currency);

            foreach ($lines as $line) {
                $total = $total->add($line->amount);
            }

            $invoice = new Invoice;
            $invoice->forceFill([
                'landlord_id' => $lease->landlord_id,
                'lease_id' => $lease->id,
                'kind' => $kind,
                'period_start' => $period?->start,
                'period_end' => $period?->end,
                'due_on' => $dueOn,
                'status' => InvoiceStatus::Open,
                'total' => $total,
                'paid_amount' => Money::zero($currency),
                'issued_at' => now(),
            ])->save();

            foreach ($lines as $line) {
                $row = new InvoiceLine;
                $row->forceFill([
                    'invoice_id' => $invoice->id,
                    'type' => $line->type,
                    'name' => $line->name,
                    'amount' => $line->amount,
                    'paid_amount' => Money::zero($currency),
                    'charge_template_id' => $line->chargeTemplateId,
                ])->save();
            }

            $this->post->handle("Invoice #{$invoice->id} issued", $lease->landlord_id, $invoice, [
                JournalLine::debit($this->accounts->receivable($lease), $total),
                JournalLine::credit($this->accounts->payable($lease), $total),
            ]);

            return $invoice;
        });
    }
}
```

`app/Modules/Billing/Events/InvoicesIssued.php`:

```php
<?php

namespace App\Modules\Billing\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched inside the issuing transaction (lease row locked) so credit allocation runs atomically.
 */
final class InvoicesIssued
{
    use Dispatchable;

    public function __construct(public readonly int $leaseId) {}
}
```

`app/Modules/Billing/Actions/GenerateInvoices.php`:

```php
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

                $issued[] = $this->issue->handle($lease, InvoiceKind::Period, $period, $period->start, $lines);
            }

            if ($issued !== []) {
                InvoicesIssued::dispatch($lease->id);
            }

            return $issued;
        });
    }
}
```

- [ ] **Step 7: Listener, command, provider, schedule**

`app/Modules/Billing/Listeners/GenerateInvoicesForNewLease.php`:

```php
<?php

namespace App\Modules\Billing\Listeners;

use App\Modules\Billing\Actions\GenerateInvoices;
use App\Modules\Tenancy\Events\LeaseCreated;

final class GenerateInvoicesForNewLease
{
    public function __construct(private readonly GenerateInvoices $generate) {}

    public function handle(LeaseCreated $event): void
    {
        $this->generate->handle($event->lease);
    }
}
```

`app/Modules/Billing/Console/GenerateInvoicesCommand.php`:

```php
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
```

`app/Modules/Billing/BillingServiceProvider.php`:

```php
<?php

namespace App\Modules\Billing;

use App\Modules\Billing\Console\GenerateInvoicesCommand;
use App\Modules\Billing\Listeners\GenerateInvoicesForNewLease;
use App\Modules\Tenancy\Events\LeaseCreated;
use App\Modules\Billing\Models\Invoice;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class BillingServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Stable alias for append-only journals.reference_type (never a class name).
        Relation::morphMap(['invoice' => Invoice::class]);

        Event::listen(LeaseCreated::class, GenerateInvoicesForNewLease::class);

        if ($this->app->runningInConsole()) {
            $this->commands([GenerateInvoicesCommand::class]);
        }
    }
}
```

In `bootstrap/providers.php` add `use App\Modules\Billing\BillingServiceProvider;` and register it after `TenancyServiceProvider::class`:

```php
return [
    AppServiceProvider::class,
    FortifyServiceProvider::class,
    IdentityServiceProvider::class,
    PortfolioServiceProvider::class,
    TenancyServiceProvider::class,
    BillingServiceProvider::class,
];
```

Append to `routes/console.php`:

```php
// After leases:sync-statuses so newly active leases are billed the same night.
Schedule::command('invoices:generate')
    ->dailyAt('00:10')
    ->timezone((string) config('ibudo.timezone'))
    ->withoutOverlapping();
```

- [ ] **Step 8: Run tests to verify they pass**

Run: `php artisan test --env=testing tests/Feature/Billing tests/Feature/ModuleBoundaryTest.php tests/Feature/Tenancy`
Expected: PASS.

- [ ] **Step 9: Full suite, lint, analyse, commit**

```bash
php artisan test --env=testing
vendor/bin/pint --dirty
vendor/bin/phpstan analyse --memory-limit=1G
git add app/Modules/Billing bootstrap/providers.php routes/console.php database/migrations/2026_12_08_000012_create_billing_tables.php tests/Concerns/AssertsLedgerInvariants.php tests/Feature/Billing tests/Feature/ModuleBoundaryTest.php
git commit -m "feat(billing): period schedule, invoice issue with ledger posting, daily generation job"
```

---

### Task 5: Payments core (offline payments, allocation, reversal)

**Files:**
- Create: `database/migrations/2026_12_08_000013_create_payments_tables.php`, `app/Modules/Payments/PaymentsServiceProvider.php`, `app/Modules/Payments/Enums/{PaymentMethod,PaymentStatus}.php`, `app/Modules/Payments/Models/{Payment,PaymentAllocation}.php`, `app/Modules/Payments/Allocation/AllocateLeasePayments.php`, `app/Modules/Payments/Actions/{RecordOfflinePayment,ReversePayment}.php`, `app/Modules/Payments/Exceptions/PaymentNotReversibleException.php`, `app/Modules/Payments/Listeners/AllocateAfterInvoicesIssued.php`, `app/Modules/Payments/Queries/LeaseAccountSummary.php`, `app/Support/IdempotencyKeyConflict.php`, `tests/Feature/Payments/AllocationTest.php`
- Modify: `bootstrap/providers.php`, `tests/Concerns/AssertsLedgerInvariants.php`
- Test: `tests/Feature/Payments/AllocationTest.php`

**Interfaces:**
- Consumes: `Invoice`, `InvoiceLine`, `InvoiceStatus`, `InvoiceLineType::orderSql()`, `Invoice::syncPaid()`, `IssueInvoice`, `InvoiceLineData`, `GenerateInvoices`, `InvoicesIssued`, `LeaseAccounts`, `PostJournal`, `JournalLine`, `Lease`, `AccessScope`.
- Produces:
  - `enum PaymentMethod: string { Offline='offline'; label(): string }`, `enum PaymentStatus: string { Succeeded='succeeded'; Reversed='reversed'; label(): string; static options(): list<array{value: string, label: string}> }`
  - `Payment` (`landlord_id`, `lease_id`, `tenant_id`, `method`, `amount: Money`, `status`, `paid_on`, `note`, `proof_path`, `recorded_by_user_id`, `reversed_at`, `reversed_by_user_id`, `reversal_reason`, `lease()`, `tenant()`, `recordedBy()`, `allocations()`, `scopeVisibleTo(Builder, AccessScope)`)
  - `PaymentAllocation` (`payment_id`, `invoice_line_id`, `amount` int)
  - `AllocateLeasePayments::handle(int $leaseId): void` (idempotent, locks the lease)
  - `RecordOfflinePayment::PROOF_DISK = 'local'`; `RecordOfflinePayment::handle(Lease, Money $amount, CarbonImmutable $paidOn, ?string $note, ?UploadedFile $proof, User $recordedBy, ?string $idempotencyKey = null): Payment` (a repeated `(landlord_id, idempotency_key)` returns the existing payment, `wasRecentlyCreated === false`, with no second write; the new proof file is deleted; a key already used on another lease, or the cross-lease unique-index race, throws `App\Support\IdempotencyKeyConflict`; a cancelled lease throws `LogicException`)
  - `ReversePayment::handle(Payment, string $reason, User $by): Payment` (throws `PaymentNotReversibleException`)
  - `LeaseAccountSummary::for(Lease): array{balance: Money, outstanding: Money, credit: Money}`
  - Test trait gains `assertLeaseLedgerMatchesInvoices(Lease)`.

- [ ] **Step 1: Write the failing tests**

Replace `tests/Concerns/AssertsLedgerInvariants.php`:

```php
<?php

namespace Tests\Concerns;

use App\Modules\Billing\Accounting\LeaseAccounts;
use App\Modules\Tenancy\Models\Lease;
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
     * Receivable balance == sum(open invoice totals - paid) - unallocated credit, plus every denormalized
     * amount and status agrees with its parts.
     */
    protected function assertLeaseLedgerMatchesInvoices(Lease $lease): void
    {
        $balance = app(LeaseAccounts::class)->receivableBalance($lease)->amount;
        $outstanding = (int) DB::table('invoices')
            ->where('lease_id', $lease->id)
            ->whereIn('status', ['open', 'partially_paid'])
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
            ->where('status', '!=', 'void')
            ->whereRaw("status <> case when paid_amount = 0 then 'open' when paid_amount = total then 'paid' else 'partially_paid' end")
            ->count(), 'An invoice status disagrees with its paid amount.');

        $this->assertEveryJournalBalances();
    }
}
```

Create `tests/Feature/Payments/AllocationTest.php`:

```php
<?php

namespace Tests\Feature\Payments;

use App\Modules\Billing\Accounting\LeaseAccounts;
use App\Modules\Billing\Actions\GenerateInvoices;
use App\Modules\Billing\Actions\IssueInvoice;
use App\Modules\Billing\Data\InvoiceLineData;
use App\Modules\Billing\Enums\InvoiceKind;
use App\Modules\Billing\Enums\InvoiceLineType;
use App\Modules\Billing\Enums\InvoiceStatus;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Payments\Actions\RecordOfflinePayment;
use App\Modules\Payments\Actions\ReversePayment;
use App\Modules\Payments\Allocation\AllocateLeasePayments;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\PaymentNotReversibleException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentAllocation;
use App\Modules\Payments\Queries\LeaseAccountSummary;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\AssertsLedgerInvariants;
use Tests\Concerns\CreatesLandlords;
use Tests\TestCase;
use App\Modules\Ledger\Exceptions\UnbalancedJournalException;
use App\Support\IdempotencyKeyConflict;

class AllocationTest extends TestCase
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

    private function record(Lease $lease, int $amount, string $paidOn = '2027-01-15', ?UploadedFile $proof = null): Payment
    {
        return app(RecordOfflinePayment::class)->handle(
            $lease,
            Money::of($amount, 'NGN'),
            CarbonImmutable::parse($paidOn),
            null,
            $proof,
            $lease->tenant->landlord->owner,
        );
    }

    /**
     * @param  list<InvoiceLineData>  $lines
     */
    private function oneOff(Lease $lease, string $dueOn, array $lines): Invoice
    {
        return app(IssueInvoice::class)->handle($lease, InvoiceKind::OneOff, null, CarbonImmutable::parse($dueOn), $lines);
    }

    public function test_payment_posts_the_ledger_and_pays_the_oldest_invoice_first(): void
    {
        $lease = $this->lease(leadDays: 30);
        app(GenerateInvoices::class)->handle($lease);

        $payment = $this->record($lease, 15_000_000);

        [$january, $february] = Invoice::query()->orderBy('due_on')->get()->all();
        $this->assertSame(InvoiceStatus::Paid, $january->status);
        $this->assertSame(InvoiceStatus::PartiallyPaid, $february->status);
        $this->assertSame(5_000_000, $february->paid_amount->amount);
        $this->assertSame(PaymentStatus::Succeeded, $payment->status);
        $this->assertSame(5_000_000, app(LeaseAccounts::class)->receivableBalance($lease)->amount);
        $journal = Journal::query()->where('reference_type', $payment->getMorphClass())->where('reference_id', $payment->id)->firstOrFail();
        $this->assertCount(2, $journal->entries);
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_lines_are_paid_rent_then_dues_then_one_off(): void
    {
        $lease = $this->lease();
        $invoice = $this->oneOff($lease, '2027-01-15', [
            new InvoiceLineData(InvoiceLineType::OneOff, 'Repair', Money::of(300, 'NGN')),
            new InvoiceLineData(InvoiceLineType::Dues, 'Service', Money::of(200, 'NGN')),
            new InvoiceLineData(InvoiceLineType::Rent, 'Rent', Money::of(1000, 'NGN')),
        ]);

        $this->record($lease, 1100);

        $paid = $invoice->lines()->get()->mapWithKeys(fn ($line) => [$line->type->value => $line->paid_amount->amount])->all();
        $this->assertSame(['rent' => 1000, 'dues' => 100, 'one_off' => 0], $paid);
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_invoices_are_paid_by_due_date_then_id(): void
    {
        $lease = $this->lease();
        $line = fn () => [new InvoiceLineData(InvoiceLineType::OneOff, 'Charge', Money::of(1000, 'NGN'))];
        $march = $this->oneOff($lease, '2027-03-01', $line());
        $febFirst = $this->oneOff($lease, '2027-02-01', $line());
        $febSecond = $this->oneOff($lease, '2027-02-01', $line());

        $this->record($lease, 1500);

        $this->assertSame(InvoiceStatus::Paid, $febFirst->fresh()?->status);
        $this->assertSame(InvoiceStatus::PartiallyPaid, $febSecond->fresh()?->status);
        $this->assertSame(InvoiceStatus::Open, $march->fresh()?->status);
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_overpayment_becomes_credit_and_is_applied_to_the_next_invoice(): void
    {
        $lease = $this->lease();
        app(GenerateInvoices::class)->handle($lease);

        $this->record($lease, 15_000_000);

        $summary = app(LeaseAccountSummary::class)->for($lease);
        $this->assertSame(5_000_000, $summary['credit']->amount);
        $this->assertSame(0, $summary['outstanding']->amount);
        $this->assertSame(-5_000_000, $summary['balance']->amount);
        $this->assertLeaseLedgerMatchesInvoices($lease);

        $this->travelTo(Carbon::parse('2027-02-01 00:10:00', 'Africa/Lagos'));
        app(GenerateInvoices::class)->handle($lease);

        $february = Invoice::query()->where('due_on', '2027-02-01')->firstOrFail();
        $this->assertSame(InvoiceStatus::PartiallyPaid, $february->status);
        $this->assertSame(5_000_000, $february->paid_amount->amount);
        $this->assertSame(0, app(LeaseAccountSummary::class)->for($lease)['credit']->amount);
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_the_oldest_payment_is_used_first(): void
    {
        $lease = $this->lease();
        $later = $this->record($lease, 3000, '2027-01-10');
        $earlier = $this->record($lease, 3000, '2027-01-05');
        $this->oneOff($lease, '2027-01-15', [new InvoiceLineData(InvoiceLineType::OneOff, 'Charge', Money::of(4000, 'NGN'))]);

        app(AllocateLeasePayments::class)->handle($lease->id);

        $this->assertSame(3000, (int) PaymentAllocation::where('payment_id', $earlier->id)->sum('amount'));
        $this->assertSame(1000, (int) PaymentAllocation::where('payment_id', $later->id)->sum('amount'));
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_allocation_is_idempotent(): void
    {
        $lease = $this->lease();
        app(GenerateInvoices::class)->handle($lease);
        $this->record($lease, 4_000_000);
        $count = PaymentAllocation::count();

        app(AllocateLeasePayments::class)->handle($lease->id);
        app(AllocateLeasePayments::class)->handle($lease->id);

        $this->assertSame($count, PaymentAllocation::count());
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_reversal_releases_allocations_and_reapplies_other_credit(): void
    {
        $lease = $this->lease();
        app(GenerateInvoices::class)->handle($lease);
        $first = $this->record($lease, 6_000_000, '2027-01-10');
        $this->record($lease, 6_000_000, '2027-01-12');
        $owner = $lease->tenant->landlord->owner;

        $reversed = app(ReversePayment::class)->handle($first, 'Cheque bounced', $owner);

        $this->assertSame(PaymentStatus::Reversed, $reversed->status);
        $this->assertSame('Cheque bounced', $reversed->reversal_reason);
        $this->assertSame($owner->id, $reversed->reversed_by_user_id);
        $this->assertNotNull($reversed->reversed_at);
        $this->assertSame(0, PaymentAllocation::where('payment_id', $first->id)->count());
        $january = Invoice::query()->firstOrFail();
        $this->assertSame(InvoiceStatus::PartiallyPaid, $january->status);
        $this->assertSame(6_000_000, $january->paid_amount->amount);
        $this->assertSame(4_000_000, app(LeaseAccounts::class)->receivableBalance($lease)->amount);
        $this->assertSame(2, Journal::query()->where('reference_type', $first->getMorphClass())->where('reference_id', $first->id)->count());
        $this->assertLeaseLedgerMatchesInvoices($lease);

        $this->expectException(PaymentNotReversibleException::class);
        app(ReversePayment::class)->handle($reversed, 'Again', $owner);
    }

    public function test_proof_is_stored_on_the_private_disk(): void
    {
        Storage::fake('local');
        $lease = $this->lease();

        $payment = $this->record($lease, 1000, proof: UploadedFile::fake()->create('receipt.pdf', 100, 'application/pdf'));

        $this->assertNotNull($payment->proof_path);
        $this->assertStringStartsWith("payment-proofs/{$lease->landlord_id}/", $payment->proof_path);
        Storage::disk('local')->assertExists($payment->proof_path);
    }

    public function test_proof_is_deleted_when_recording_fails(): void
    {
        Storage::fake('local');
        $lease = $this->lease();

        try {
            app(RecordOfflinePayment::class)->handle(
                $lease,
                Money::of(1000, 'USD'),
                CarbonImmutable::parse('2027-01-15'),
                null,
                UploadedFile::fake()->create('receipt.pdf', 100, 'application/pdf'),
                $lease->tenant->landlord->owner,
            );
            $this->fail('A payment in the wrong currency was recorded.');
        } catch (UnbalancedJournalException) {
            $this->assertSame([], Storage::disk('local')->allFiles());
            $this->assertSame(0, Payment::count());
        }
    }

    public function test_a_repeated_idempotency_key_returns_the_existing_payment(): void
    {
        Storage::fake('local');
        $lease = $this->lease();
        $owner = $lease->tenant->landlord->owner;
        $key = '8f14e45f-ceea-4e7a-9d3b-1d2c3b4a5f60';
        $record = fn () => app(RecordOfflinePayment::class)->handle(
            $lease,
            Money::of(1000, 'NGN'),
            CarbonImmutable::parse('2027-01-15'),
            null,
            UploadedFile::fake()->create('receipt.pdf', 10, 'application/pdf'),
            $owner,
            $key,
        );

        $first = $record();
        $second = $record();

        $this->assertTrue($first->wasRecentlyCreated);
        $this->assertFalse($second->wasRecentlyCreated);
        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Payment::count());
        $this->assertSame(1, Journal::query()->where('reference_type', $first->getMorphClass())->count());
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->assertLeaseLedgerMatchesInvoices($lease);

        // The same key on another lease of the landlord is a conflict, not a replay.
        $other = Lease::factory()
            ->for(Unit::factory()->for(Property::factory()->for($lease->tenant->landlord)))
            ->create(['period' => LeasePeriod::Monthly, 'rent' => Money::of(10_000_000, 'NGN')]);
        $this->expectException(IdempotencyKeyConflict::class);
        app(RecordOfflinePayment::class)->handle($other, Money::of(1000, 'NGN'), CarbonImmutable::parse('2027-01-15'), null, null, $owner, $key);
    }
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test --env=testing tests/Feature/Payments/AllocationTest.php`
Expected: FAIL (Payments classes and tables missing).

- [ ] **Step 3: Migration**

Create `database/migrations/2026_12_08_000013_create_payments_tables.php` (Phase 4 adds provider columns in its own migration):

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
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('landlord_id')->constrained()->restrictOnDelete();
            $table->foreignId('lease_id')->constrained()->restrictOnDelete();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('method', 20);
            $table->bigInteger('amount');
            $table->char('currency', 3);
            $table->string('status', 20);
            $table->date('paid_on');
            $table->string('note', 500)->nullable();
            $table->string('proof_path')->nullable();
            $table->foreignId('recorded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reversed_at')->nullable();
            $table->foreignId('reversed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reversal_reason', 500)->nullable();
            $table->uuid('idempotency_key')->nullable();
            $table->timestamps();

            $table->index(['lease_id', 'status', 'paid_on']);
            $table->index(['landlord_id', 'paid_on']);
            // A form submission carries a key; a repeated key is the same payment (double click, retry).
            $table->unique(['landlord_id', 'idempotency_key']);
        });

        Schema::create('payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained()->restrictOnDelete();
            $table->foreignId('invoice_line_id')->constrained()->restrictOnDelete();
            $table->bigInteger('amount');
            $table->timestamps();

            $table->index('payment_id');
            $table->index('invoice_line_id');
        });

        DB::statement('ALTER TABLE payments ADD CONSTRAINT payments_amount_positive CHECK (amount > 0)');
        DB::statement("ALTER TABLE payments ADD CONSTRAINT payments_reversal_consistent CHECK ((status = 'reversed') = (reversed_at IS NOT NULL))");
        DB::statement('ALTER TABLE payment_allocations ADD CONSTRAINT payment_allocations_amount_positive CHECK (amount > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_allocations');
        Schema::dropIfExists('payments');
    }
};
```

- [ ] **Step 4: Enums, models, exception**

`app/Modules/Payments/Enums/PaymentMethod.php`:

```php
<?php

namespace App\Modules\Payments\Enums;

enum PaymentMethod: string
{
    case Offline = 'offline';

    public function label(): string
    {
        return match ($this) {
            self::Offline => 'Recorded offline',
        };
    }
}
```

`app/Modules/Payments/Enums/PaymentStatus.php`:

```php
<?php

namespace App\Modules\Payments\Enums;

enum PaymentStatus: string
{
    case Succeeded = 'succeeded';
    case Reversed = 'reversed';

    public function label(): string
    {
        return match ($this) {
            self::Succeeded => 'Received',
            self::Reversed => 'Reversed',
        };
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $status) => ['value' => $status->value, 'label' => $status->label()], self::cases());
    }
}
```

`app/Modules/Payments/Exceptions/PaymentNotReversibleException.php`:

```php
<?php

namespace App\Modules\Payments\Exceptions;

use RuntimeException;

final class PaymentNotReversibleException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('This payment has already been reversed.');
    }
}
```

`app/Modules/Payments/Models/PaymentAllocation.php`:

```php
<?php

namespace App\Modules\Payments\Models;

use App\Modules\Billing\Models\InvoiceLine;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $payment_id
 * @property int $invoice_line_id
 * @property int $amount
 * @property-read InvoiceLine $invoiceLine
 */
class PaymentAllocation extends Model
{
    protected function casts(): array
    {
        return ['amount' => 'integer'];
    }

    /**
     * @return BelongsTo<InvoiceLine, $this>
     */
    public function invoiceLine(): BelongsTo
    {
        return $this->belongsTo(InvoiceLine::class);
    }
}
```

`app/Modules/Payments/Models/Payment.php`:

```php
<?php

namespace App\Modules\Payments\Models;

use App\Models\User;
use App\Modules\Payments\Enums\PaymentMethod;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Portfolio\Access\AccessScope;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Casts\MoneyCast;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $landlord_id
 * @property int $lease_id
 * @property int $tenant_id
 * @property PaymentMethod $method
 * @property Money $amount
 * @property PaymentStatus $status
 * @property CarbonImmutable $paid_on
 * @property string|null $note
 * @property string|null $proof_path
 * @property int|null $recorded_by_user_id
 * @property Carbon|null $reversed_at
 * @property int|null $reversed_by_user_id
 * @property string|null $reversal_reason
 * @property string|null $idempotency_key
 * @property Carbon|null $created_at
 * @property-read Lease $lease
 * @property-read Tenant $tenant
 * @property-read User|null $recordedBy
 * @property-read Collection<int, PaymentAllocation> $allocations
 */
class Payment extends Model
{
    protected function casts(): array
    {
        return [
            'method' => PaymentMethod::class,
            'status' => PaymentStatus::class,
            'amount' => MoneyCast::class.':amount,currency',
            'paid_on' => 'immutable_date',
            'reversed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Lease, $this>
     */
    public function lease(): BelongsTo
    {
        return $this->belongsTo(Lease::class);
    }

    /**
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }

    /**
     * @return HasMany<PaymentAllocation, $this>
     */
    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class);
    }

    /**
     * Payments on leases the scope can see.
     *
     * @param  Builder<Payment>  $query
     */
    public function scopeVisibleTo(Builder $query, AccessScope $scope): void
    {
        $query->where('payments.landlord_id', $scope->landlordId);

        if (! $scope->coversAllProperties()) {
            $query->whereIn('payments.lease_id', Lease::query()->visibleTo($scope)->select('leases.id'));
        }
    }
}
```

- [ ] **Step 5: Allocation, recording, reversal**

`app/Modules/Payments/Allocation/AllocateLeasePayments.php`:

```php
<?php

namespace App\Modules\Payments\Allocation;

use App\Modules\Billing\Enums\InvoiceLineType;
use App\Modules\Billing\Enums\InvoiceStatus;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\InvoiceLine;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentAllocation;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Applies unallocated money of succeeded payments (oldest paid_on, then id) to open lines (invoice due_on, then
 * invoice id, then rent, dues, late fee, one-off, then line id). Incremental and idempotent.
 */
final class AllocateLeasePayments
{
    public function handle(int $leaseId): void
    {
        DB::transaction(function () use ($leaseId): void {
            $lease = Lease::query()->whereKey($leaseId)->lockForUpdate()->firstOrFail();
            $currency = $lease->rent->currency;

            /** @var list<array{id: int, left: int}> $credits */
            $credits = array_values(Payment::query()
                ->where('lease_id', $leaseId)
                ->where('status', PaymentStatus::Succeeded->value)
                ->withSum('allocations', 'amount')
                ->orderBy('paid_on')
                ->orderBy('id')
                ->get()
                ->map(fn (Payment $payment) => [
                    'id' => $payment->id,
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
                ->whereIn('invoices.status', [InvoiceStatus::Open->value, InvoiceStatus::PartiallyPaid->value])
                ->whereColumn('invoice_lines.paid_amount', '<', 'invoice_lines.amount')
                ->orderBy('invoices.due_on')
                ->orderBy('invoices.id')
                ->orderByRaw(InvoiceLineType::orderSql('invoice_lines.type'))
                ->orderBy('invoice_lines.id')
                ->get();

            $touched = [];
            $index = 0;
            $count = count($credits);

            foreach ($lines as $line) {
                $need = $line->amount->amount - $line->paid_amount->amount;
                $applied = 0;

                while ($need > 0 && $index < $count) {
                    $take = min($need, $credits[$index]['left']);

                    $allocation = new PaymentAllocation;
                    $allocation->forceFill([
                        'payment_id' => $credits[$index]['id'],
                        'invoice_line_id' => $line->id,
                        'amount' => $take,
                    ])->save();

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
                    $touched[$line->invoice_id] = true;
                }

                if ($index >= $count) {
                    break;
                }
            }

            Invoice::query()->whereKey(array_keys($touched))->get()->each(fn (Invoice $invoice) => $invoice->syncPaid());
        });
    }
}
```

`app/Modules/Payments/Actions/RecordOfflinePayment.php`:

```php
<?php

namespace App\Modules\Payments\Actions;

use App\Models\User;
use App\Modules\Billing\Accounting\LeaseAccounts;
use App\Modules\Ledger\Posting\JournalLine;
use App\Modules\Ledger\Posting\PostJournal;
use App\Modules\Payments\Allocation\AllocateLeasePayments;
use App\Modules\Payments\Enums\PaymentMethod;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Money;
use Carbon\CarbonImmutable;
use App\Support\IdempotencyKeyConflict;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * The tenant paid the landlord directly: Dr landlord payable / Cr tenant receivable, then allocate.
 */
final class RecordOfflinePayment
{
    public const PROOF_DISK = 'local';

    public function __construct(
        private readonly PostJournal $post,
        private readonly LeaseAccounts $accounts,
        private readonly AllocateLeasePayments $allocate,
    ) {}

    public function handle(
        Lease $lease,
        Money $amount,
        CarbonImmutable $paidOn,
        ?string $note,
        ?UploadedFile $proof,
        User $recordedBy,
        ?string $idempotencyKey = null,
    ): Payment {
        if ($amount->amount <= 0) {
            throw new InvalidArgumentException('A payment must be more than zero.');
        }

        $path = null;

        if ($proof !== null) {
            $stored = $proof->store("payment-proofs/{$lease->landlord_id}", self::PROOF_DISK);

            if ($stored === false) {
                throw new RuntimeException('The proof file could not be stored.');
            }

            $path = $stored;
        }

        try {
            $payment = DB::transaction(function () use ($lease, $amount, $paidOn, $note, $path, $recordedBy, $idempotencyKey): Payment {
                $locked = Lease::query()->whereKey($lease->id)->lockForUpdate()->firstOrFail();

                // Re-checked under the lock: a cancel may have committed after the policy check.
                if ($locked->isCancelled()) {
                    throw new LogicException('This lease was cancelled.');
                }

                // The lease lock serializes a double submit, so the second request sees the first one's row.
                if ($idempotencyKey !== null) {
                    $existing = Payment::query()
                        ->where('landlord_id', $locked->landlord_id)
                        ->where('idempotency_key', $idempotencyKey)
                        ->first();

                    if ($existing !== null) {
                        if ($existing->lease_id !== $locked->id) {
                            throw new IdempotencyKeyConflict;
                        }

                        return $existing;
                    }
                }

                $payment = new Payment;
                $payment->forceFill([
                    'landlord_id' => $locked->landlord_id,
                    'lease_id' => $locked->id,
                    'tenant_id' => $locked->tenant_id,
                    'method' => PaymentMethod::Offline,
                    'amount' => $amount,
                    'status' => PaymentStatus::Succeeded,
                    'paid_on' => $paidOn,
                    'note' => $note,
                    'proof_path' => $path,
                    'recorded_by_user_id' => $recordedBy->id,
                    'idempotency_key' => $idempotencyKey,
                ])->save();

                $this->post->handle("Offline payment #{$payment->id} recorded", $locked->landlord_id, $payment, [
                    JournalLine::debit($this->accounts->payable($locked), $amount),
                    JournalLine::credit($this->accounts->receivable($locked), $amount),
                ]);

                $this->allocate->handle($locked->id);

                return $payment;
            });
        } catch (Throwable $e) {
            if ($path !== null) {
                Storage::disk(self::PROOF_DISK)->delete($path);
            }

            // Same key posted to two leases at once: the lease locks do not serialize them, the unique index does.
            if ($e instanceof UniqueConstraintViolationException && $idempotencyKey !== null) {
                throw new IdempotencyKeyConflict;
            }

            throw $e;
        }

        if (! $payment->wasRecentlyCreated && $path !== null) {
            Storage::disk(self::PROOF_DISK)->delete($path);
        }

        return $payment;
    }
}
```

`app/Support/IdempotencyKeyConflict.php` (shared by Payments and Billing, so it lives outside the modules):

```php
<?php

namespace App\Support;

use RuntimeException;

/**
 * An idempotency key was already used for a different record (stale form or crafted request).
 */
final class IdempotencyKeyConflict extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('This form was already used for another lease. Reload the page and try again.');
    }
}
```

`app/Modules/Payments/Actions/ReversePayment.php`:

```php
<?php

namespace App\Modules\Payments\Actions;

use App\Models\User;
use App\Modules\Billing\Accounting\LeaseAccounts;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\InvoiceLine;
use App\Modules\Ledger\Posting\JournalLine;
use App\Modules\Ledger\Posting\PostJournal;
use App\Modules\Payments\Allocation\AllocateLeasePayments;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\PaymentNotReversibleException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Tenancy\Models\Lease;
use Illuminate\Support\Facades\DB;

/**
 * Undo a recorded payment: release its allocations, post the mirror journal, mark it reversed, then let other
 * credit flow into the freed lines.
 */
final class ReversePayment
{
    public function __construct(
        private readonly PostJournal $post,
        private readonly LeaseAccounts $accounts,
        private readonly AllocateLeasePayments $allocate,
    ) {}

    public function handle(Payment $payment, string $reason, User $by): Payment
    {
        return DB::transaction(function () use ($payment, $reason, $by): Payment {
            $lease = Lease::query()->whereKey($payment->lease_id)->lockForUpdate()->firstOrFail();
            $payment = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($payment->status !== PaymentStatus::Succeeded) {
                throw new PaymentNotReversibleException;
            }

            $allocations = $payment->allocations()->get();

            foreach ($allocations as $allocation) {
                InvoiceLine::query()->whereKey($allocation->invoice_line_id)->decrement('paid_amount', $allocation->amount);
            }

            $invoiceIds = InvoiceLine::query()
                ->whereIn('id', $allocations->pluck('invoice_line_id'))
                ->distinct()
                ->pluck('invoice_id');

            $payment->allocations()->delete();

            Invoice::query()->whereKey($invoiceIds)->get()->each(fn (Invoice $invoice) => $invoice->syncPaid());

            $this->post->handle("Offline payment #{$payment->id} reversed", $lease->landlord_id, $payment, [
                JournalLine::debit($this->accounts->receivable($lease), $payment->amount),
                JournalLine::credit($this->accounts->payable($lease), $payment->amount),
            ]);

            $payment->forceFill([
                'status' => PaymentStatus::Reversed,
                'reversed_at' => now(),
                'reversed_by_user_id' => $by->id,
                'reversal_reason' => $reason,
            ])->save();

            $this->allocate->handle($lease->id);

            return $payment;
        });
    }
}
```

`app/Modules/Payments/Queries/LeaseAccountSummary.php`:

```php
<?php

namespace App\Modules\Payments\Queries;

use App\Modules\Billing\Accounting\LeaseAccounts;
use App\Modules\Billing\Enums\InvoiceStatus;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentAllocation;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

final class LeaseAccountSummary
{
    public function __construct(private readonly LeaseAccounts $accounts) {}

    /**
     * balance: ledger receivable (positive owes, negative credit); outstanding: unpaid open invoices;
     * credit: unallocated payment money. Invariant: balance = outstanding - credit.
     *
     * @return array{balance: Money, outstanding: Money, credit: Money}
     */
    public function for(Lease $lease): array
    {
        $currency = $lease->rent->currency;

        $outstanding = (int) Invoice::query()
            ->where('lease_id', $lease->id)
            ->whereIn('status', [InvoiceStatus::Open->value, InvoiceStatus::PartiallyPaid->value])
            ->sum(DB::raw('total - paid_amount'));

        $succeeded = Payment::query()->where('lease_id', $lease->id)->where('status', PaymentStatus::Succeeded->value);
        $paid = (int) (clone $succeeded)->sum('amount');
        $allocated = (int) PaymentAllocation::query()->whereIn('payment_id', (clone $succeeded)->select('id'))->sum('amount');

        return [
            'balance' => $this->accounts->receivableBalance($lease),
            'outstanding' => Money::of($outstanding, $currency),
            'credit' => Money::of($paid - $allocated, $currency),
        ];
    }
}
```

- [ ] **Step 6: Listener and provider**

`app/Modules/Payments/Listeners/AllocateAfterInvoicesIssued.php`:

```php
<?php

namespace App\Modules\Payments\Listeners;

use App\Modules\Billing\Events\InvoicesIssued;
use App\Modules\Payments\Allocation\AllocateLeasePayments;

final class AllocateAfterInvoicesIssued
{
    public function __construct(private readonly AllocateLeasePayments $allocate) {}

    public function handle(InvoicesIssued $event): void
    {
        $this->allocate->handle($event->leaseId);
    }
}
```

`app/Modules/Payments/PaymentsServiceProvider.php`:

```php
<?php

namespace App\Modules\Payments;

use App\Modules\Billing\Events\InvoicesIssued;
use App\Modules\Payments\Listeners\AllocateAfterInvoicesIssued;
use App\Modules\Payments\Models\Payment;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class PaymentsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Stable alias for append-only journals.reference_type (never a class name).
        Relation::morphMap(['payment' => Payment::class]);

        Event::listen(InvoicesIssued::class, AllocateAfterInvoicesIssued::class);
    }
}
```

In `bootstrap/providers.php` add `use App\Modules\Payments\PaymentsServiceProvider;` and append `PaymentsServiceProvider::class,` after `BillingServiceProvider::class,`.

- [ ] **Step 7: Run tests to verify they pass**

Run: `php artisan test --env=testing tests/Feature/Payments tests/Feature/Billing`
Expected: PASS.

- [ ] **Step 8: Full suite, lint, analyse, commit**

```bash
php artisan test --env=testing
vendor/bin/pint --dirty
vendor/bin/phpstan analyse --memory-limit=1G
git add app/Modules/Payments app/Support/IdempotencyKeyConflict.php bootstrap/providers.php database/migrations/2026_12_08_000013_create_payments_tables.php tests/Concerns/AssertsLedgerInvariants.php tests/Feature/Payments
git commit -m "feat(payments): offline payments with oldest-first allocation, credit and reversal"
```

---

### Task 6: One-off charges and voiding

**Files:**
- Create: `app/Modules/Billing/Actions/CreateOneOffCharge.php`, `app/Modules/Billing/Actions/VoidInvoice.php`, `app/Modules/Billing/Exceptions/InvoiceNotVoidableException.php`, `tests/Feature/Billing/OneOffAndVoidTest.php`
- Test: `tests/Feature/Billing/OneOffAndVoidTest.php`

**Interfaces:**
- Consumes: `IssueInvoice`, `InvoiceLineData`, `InvoicesIssued`, `LeaseAccounts`, `PostJournal`, `JournalLine`, `GenerateInvoices` (test), `RecordOfflinePayment` (test), `App\Support\IdempotencyKeyConflict` (Task 5), `Lease::isCancelled()` (Task 3).
- Produces:
  - `CreateOneOffCharge::handle(Lease, string $name, Money $amount, CarbonImmutable $dueOn, ?string $idempotencyKey = null): Invoice` (kind `one_off`, one `one_off` line, posted, then `InvoicesIssued` so credit applies; a repeated `(landlord_id, idempotency_key)` returns the existing invoice, `wasRecentlyCreated === false`, with no second write; a key already used on another lease throws `App\Support\IdempotencyKeyConflict`; a cancelled lease throws `LogicException`)
  - `VoidInvoice::handle(Invoice, User $by): Invoice` (Dr payable / Cr receivable for the total, status `void`, `voided_at`, `voided_by_user_id`)
  - `InvoiceNotVoidableException` with user-facing messages `This invoice is already void.` / `Only invoices with no payments applied can be voided. Reverse the payments first.`

- [ ] **Step 1: Write the failing tests**

Create `tests/Feature/Billing/OneOffAndVoidTest.php`:

```php
<?php

namespace Tests\Feature\Billing;

use App\Modules\Billing\Accounting\LeaseAccounts;
use App\Modules\Billing\Actions\CreateOneOffCharge;
use App\Modules\Billing\Actions\GenerateInvoices;
use App\Modules\Billing\Actions\VoidInvoice;
use App\Modules\Billing\Enums\InvoiceKind;
use App\Modules\Billing\Enums\InvoiceLineType;
use App\Modules\Billing\Enums\InvoiceStatus;
use App\Modules\Billing\Exceptions\InvoiceNotVoidableException;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Payments\Actions\RecordOfflinePayment;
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

class OneOffAndVoidTest extends TestCase
{
    use AssertsLedgerInvariants, CreatesLandlords, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-15 10:00:00', 'Africa/Lagos'));
    }

    private function lease(): Lease
    {
        $landlord = $this->createLandlord();
        $landlord->forceFill(['invoice_lead_days' => 0])->save();
        $unit = Unit::factory()->for(Property::factory()->for($landlord))->create();

        return Lease::factory()->for($unit)->for(Tenant::factory()->for($landlord))->create([
            'period' => LeasePeriod::Monthly,
            'rent' => Money::of(10_000_000, 'NGN'),
        ]);
    }

    public function test_one_off_charge_is_a_standalone_posted_invoice_that_uses_credit(): void
    {
        $lease = $this->lease();
        app(RecordOfflinePayment::class)->handle($lease, Money::of(5000, 'NGN'), CarbonImmutable::parse('2027-01-10'), null, null, $lease->tenant->landlord->owner);

        $invoice = app(CreateOneOffCharge::class)->handle($lease, 'Broken window', Money::of(3000, 'NGN'), CarbonImmutable::parse('2027-01-20'));

        $invoice->refresh()->load('lines');
        $this->assertSame(InvoiceKind::OneOff, $invoice->kind);
        $this->assertNull($invoice->period_start);
        $this->assertSame('2027-01-20', $invoice->due_on->toDateString());
        $this->assertCount(1, $invoice->lines);
        $this->assertSame(InvoiceLineType::OneOff, $invoice->lines[0]->type);
        $this->assertSame('Broken window', $invoice->lines[0]->name);
        $this->assertSame(InvoiceStatus::Paid, $invoice->status);
        $this->assertSame(2000, app(LeaseAccountSummary::class)->for($lease)['credit']->amount);
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_a_repeated_idempotency_key_returns_the_existing_charge(): void
    {
        $lease = $this->lease();
        $key = '0b6f8f3e-5a7c-4d2e-9f1a-2b3c4d5e6f70';
        $charge = fn () => app(CreateOneOffCharge::class)->handle($lease, 'Key', Money::of(500, 'NGN'), CarbonImmutable::parse('2027-01-20'), $key);

        $first = $charge();
        $second = $charge();

        $this->assertTrue($first->wasRecentlyCreated);
        $this->assertFalse($second->wasRecentlyCreated);
        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Invoice::count());
        $this->assertSame(1, Journal::count());
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_voiding_reverses_the_ledger_and_the_period_is_not_billed_again(): void
    {
        $lease = $this->lease();
        app(GenerateInvoices::class)->handle($lease);
        $invoice = Invoice::query()->firstOrFail();
        $owner = $lease->tenant->landlord->owner;

        $voided = app(VoidInvoice::class)->handle($invoice, $owner);

        $this->assertSame(InvoiceStatus::Void, $voided->status);
        $this->assertNotNull($voided->voided_at);
        $this->assertSame($owner->id, $voided->voided_by_user_id);
        $this->assertTrue(app(LeaseAccounts::class)->receivableBalance($lease)->isZero());
        $this->assertSame(2, Journal::query()->where('reference_type', $invoice->getMorphClass())->where('reference_id', $invoice->id)->count());

        app(GenerateInvoices::class)->handle($lease);
        $this->assertSame(1, Invoice::count());
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_invoices_with_payments_or_already_void_cannot_be_voided(): void
    {
        $lease = $this->lease();
        $owner = $lease->tenant->landlord->owner;
        app(GenerateInvoices::class)->handle($lease);
        $paid = Invoice::query()->firstOrFail();
        app(RecordOfflinePayment::class)->handle($lease, Money::of(100, 'NGN'), CarbonImmutable::parse('2027-01-15'), null, null, $owner);
        $charge = app(CreateOneOffCharge::class)->handle($lease, 'Fee', Money::of(500, 'NGN'), CarbonImmutable::parse('2027-01-15'));
        app(VoidInvoice::class)->handle($charge, $owner);

        foreach ([[$paid, 'Only invoices with no payments applied can be voided. Reverse the payments first.'], [$charge, 'This invoice is already void.']] as [$invoice, $message]) {
            try {
                app(VoidInvoice::class)->handle($invoice, $owner);
                $this->fail('Voided an invoice that should not be voidable.');
            } catch (InvoiceNotVoidableException $e) {
                $this->assertSame($message, $e->getMessage());
            }
        }

        $this->assertSame(InvoiceStatus::PartiallyPaid, $paid->fresh()?->status);
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test --env=testing tests/Feature/Billing/OneOffAndVoidTest.php`
Expected: FAIL (classes missing).

- [ ] **Step 3: Implement**

`app/Modules/Billing/Exceptions/InvoiceNotVoidableException.php`:

```php
<?php

namespace App\Modules\Billing\Exceptions;

use RuntimeException;

final class InvoiceNotVoidableException extends RuntimeException {}
```

`app/Modules/Billing/Actions/CreateOneOffCharge.php`:

```php
<?php

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Data\InvoiceLineData;
use App\Modules\Billing\Enums\InvoiceKind;
use App\Modules\Billing\Enums\InvoiceLineType;
use App\Modules\Billing\Events\InvoicesIssued;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Money;
use App\Support\IdempotencyKeyConflict;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use LogicException;

final class CreateOneOffCharge
{
    public function __construct(private readonly IssueInvoice $issue) {}

    public function handle(Lease $lease, string $name, Money $amount, CarbonImmutable $dueOn, ?string $idempotencyKey = null): Invoice
    {
        try {
            return $this->issueOnce($lease, $name, $amount, $dueOn, $idempotencyKey);
        } catch (UniqueConstraintViolationException $e) {
            // Same key posted to two leases at once: the lease locks do not serialize them, the unique index does.
            if ($idempotencyKey !== null) {
                throw new IdempotencyKeyConflict;
            }

            throw $e;
        }
    }

    private function issueOnce(Lease $lease, string $name, Money $amount, CarbonImmutable $dueOn, ?string $idempotencyKey): Invoice
    {
        return DB::transaction(function () use ($lease, $name, $amount, $dueOn, $idempotencyKey): Invoice {
            $lease = Lease::query()->whereKey($lease->id)->lockForUpdate()->firstOrFail();

            // Re-checked under the lock: a cancel may have committed after the policy check.
            if ($lease->isCancelled()) {
                throw new LogicException('This lease was cancelled.');
            }

            // The lease lock serializes a double submit, so the second request sees the first one's row.
            if ($idempotencyKey !== null) {
                $existing = Invoice::query()
                    ->where('landlord_id', $lease->landlord_id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existing !== null) {
                    if ($existing->lease_id !== $lease->id) {
                        throw new IdempotencyKeyConflict;
                    }

                    return $existing;
                }
            }

            $invoice = $this->issue->handle($lease, InvoiceKind::OneOff, null, $dueOn, [
                new InvoiceLineData(InvoiceLineType::OneOff, $name, $amount),
            ]);
            $invoice->forceFill(['idempotency_key' => $idempotencyKey])->save();

            InvoicesIssued::dispatch($lease->id);

            return $invoice;
        });
    }
}
```

`app/Modules/Billing/Actions/VoidInvoice.php`:

```php
<?php

namespace App\Modules\Billing\Actions;

use App\Models\User;
use App\Modules\Billing\Accounting\LeaseAccounts;
use App\Modules\Billing\Enums\InvoiceStatus;
use App\Modules\Billing\Exceptions\InvoiceNotVoidableException;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Ledger\Posting\JournalLine;
use App\Modules\Ledger\Posting\PostJournal;
use App\Modules\Tenancy\Models\Lease;
use Illuminate\Support\Facades\DB;

/**
 * Cancel an unpaid invoice with a mirror journal. The lease row lock serializes against allocation, so
 * paid_amount cannot change between the check and the void.
 */
final class VoidInvoice
{
    public function __construct(
        private readonly PostJournal $post,
        private readonly LeaseAccounts $accounts,
    ) {}

    public function handle(Invoice $invoice, User $by): Invoice
    {
        return DB::transaction(function () use ($invoice, $by): Invoice {
            $lease = Lease::query()->whereKey($invoice->lease_id)->lockForUpdate()->firstOrFail();
            $invoice = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if ($invoice->status === InvoiceStatus::Void) {
                throw new InvoiceNotVoidableException('This invoice is already void.');
            }

            if (! $invoice->paid_amount->isZero()) {
                throw new InvoiceNotVoidableException('Only invoices with no payments applied can be voided. Reverse the payments first.');
            }

            $this->post->handle("Invoice #{$invoice->id} voided", $lease->landlord_id, $invoice, [
                JournalLine::debit($this->accounts->payable($lease), $invoice->total),
                JournalLine::credit($this->accounts->receivable($lease), $invoice->total),
            ]);

            $invoice->forceFill([
                'status' => InvoiceStatus::Void,
                'voided_at' => now(),
                'voided_by_user_id' => $by->id,
            ])->save();

            return $invoice;
        });
    }
}
```

- [ ] **Step 4: Run tests to verify they pass**

Run: `php artisan test --env=testing tests/Feature/Billing tests/Feature/Payments`
Expected: PASS.

- [ ] **Step 5: Lint, analyse, commit**

```bash
vendor/bin/pint --dirty
vendor/bin/phpstan analyse --memory-limit=1G
git add app/Modules/Billing tests/Feature/Billing/OneOffAndVoidTest.php
git commit -m "feat(billing): one-off charges and voiding unpaid invoices"
```

---

### Task 7: Money permissions and policies

**Files:**
- Create: `app/Modules/Billing/Policies/LeaseCharges.php`, `app/Modules/Billing/Policies/ChargeTemplatePolicy.php`, `app/Modules/Billing/Policies/InvoicePolicy.php`, `app/Modules/Payments/Policies/PaymentPolicy.php`, `tests/Feature/Billing/BillingPolicyTest.php`, `tests/Feature/Payments/PaymentPolicyTest.php`
- Modify: `app/Modules/Portfolio/Enums/LandlordPermission.php`, `app/Modules/Portfolio/Http/Requests/ManagerAccessRequest.php`, `app/Modules/Tenancy/Policies/LeasePolicy.php`, `app/Modules/Billing/BillingServiceProvider.php`, `app/Modules/Payments/PaymentsServiceProvider.php`, `resources/js/components/manager-access-fields.tsx`, `tests/Feature/Portfolio/ManagerManagementTest.php`
- Test: `tests/Feature/Billing/BillingPolicyTest.php`, `tests/Feature/Payments/PaymentPolicyTest.php`, `tests/Feature/Portfolio/ManagerManagementTest.php`

**Interfaces:**
- Consumes: `LandlordAccess::allows()`, `LandlordAccess::forUser()`, `CurrentLandlord`, `Lease`, `Invoice`, `ChargeTemplate`, `Payment`, `GenerateInvoices`, `RecordOfflinePayment`.
- Produces:
  - `LandlordPermission::assignable()` = `[PropertiesManage, TenantsView, TenantsCreate, TenantsEdit, LeasesManage, ChargesManage, PaymentsView, PaymentsRecordOffline]`; `LandlordPermission::needsTenantsView(): bool`
  - Manager form error message `Tenant, lease, charge and payment actions need "View tenants".`
  - `LeasePolicy::view(User, Lease): bool` (tenants.view + scope)
  - `ChargeTemplatePolicy::create(User, Lease)`, `update(User, ChargeTemplate)`, `delete(User, ChargeTemplate)`; every `create` (dues, one-off, payment) is false for a cancelled lease (`Lease::isCancelled()`, Task 3)
  - `InvoicePolicy::create(User, Lease)` (one-off), `InvoicePolicy::voidInvoice(User, Invoice)`
  - `PaymentPolicy::viewAny(User)`, `view(User, Payment)`, `create(User, Lease)`, `reverse(User, Payment)`
  - Gate usage: `Gate::allows('create', [ChargeTemplate::class, $lease])`, `Gate::allows('create', [Invoice::class, $lease])`, `Gate::allows('voidInvoice', $invoice)`, `Gate::allows('create', [Payment::class, $lease])`, `Gate::allows('reverse', $payment)`, `Gate::allows('viewAny', Payment::class)`, `Gate::allows('view', $lease)`

- [ ] **Step 1: Write the failing tests**

Create `tests/Feature/Billing/BillingPolicyTest.php`:

```php
<?php

namespace Tests\Feature\Billing;

use App\Models\User;
use App\Modules\Billing\Actions\GenerateInvoices;
use App\Modules\Billing\Models\ChargeTemplate;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\ManagerScope;
use App\Modules\Portfolio\Models\Landlord;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Tests\Concerns\CreatesLandlords;
use Tests\Concerns\CreatesManagers;
use Tests\TestCase;

class BillingPolicyTest extends TestCase
{
    use CreatesLandlords, CreatesManagers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-15 10:00:00', 'Africa/Lagos'));
    }

    /**
     * @return array{Landlord, Property, Lease, Lease}
     */
    private function portfolio(): array
    {
        $landlord = $this->createLandlord();
        $propertyA = Property::factory()->for($landlord)->create();
        $propertyB = Property::factory()->for($landlord)->create();
        $leaseA = Lease::factory()->for(Unit::factory()->for($propertyA))->create();
        $leaseB = Lease::factory()->for(Unit::factory()->for($propertyB))->create();

        return [$landlord, $propertyA, $leaseA, $leaseB];
    }

    private function allows(User $user, Landlord $landlord, string $ability, mixed $arguments): bool
    {
        app(CurrentLandlord::class)->set($landlord);
        app(LandlordAccess::class)->flush();

        return Gate::forUser($user)->allows($ability, $arguments);
    }

    private function invoice(Lease $lease): Invoice
    {
        app(GenerateInvoices::class)->handle($lease);

        return Invoice::query()->where('lease_id', $lease->id)->firstOrFail();
    }

    public function test_owner_manages_charges_on_every_lease(): void
    {
        [$landlord, , $leaseA, $leaseB] = $this->portfolio();
        $template = ChargeTemplate::newFor($leaseB, 'Service', Money::of(100, 'NGN'));

        $this->assertTrue($this->allows($landlord->owner, $landlord, 'create', [ChargeTemplate::class, $leaseA]));
        $this->assertTrue($this->allows($landlord->owner, $landlord, 'update', $template));
        $this->assertTrue($this->allows($landlord->owner, $landlord, 'delete', $template));
        $this->assertTrue($this->allows($landlord->owner, $landlord, 'create', [Invoice::class, $leaseB]));
        $this->assertTrue($this->allows($landlord->owner, $landlord, 'voidInvoice', $this->invoice($leaseA)));
        $this->assertTrue($this->allows($landlord->owner, $landlord, 'view', $leaseA));
    }

    public function test_selected_manager_needs_charges_manage_tenants_view_and_scope(): void
    {
        [$landlord, $propertyA, $leaseA, $leaseB] = $this->portfolio();
        $full = $this->createManager($landlord, ManagerScope::Selected, [LandlordPermission::TenantsView, LandlordPermission::ChargesManage], [$propertyA])->manager;
        $noView = $this->createManager($landlord, ManagerScope::Selected, [LandlordPermission::ChargesManage], [$propertyA])->manager;
        $viewOnly = $this->createManager($landlord, ManagerScope::Selected, [LandlordPermission::TenantsView], [$propertyA])->manager;
        $invoiceA = $this->invoice($leaseA);
        $invoiceB = $this->invoice($leaseB);
        $templateA = ChargeTemplate::newFor($leaseA, 'Service', Money::of(100, 'NGN'));

        $this->assertTrue($this->allows($full, $landlord, 'create', [ChargeTemplate::class, $leaseA]));
        $this->assertTrue($this->allows($full, $landlord, 'update', $templateA));
        $this->assertTrue($this->allows($full, $landlord, 'create', [Invoice::class, $leaseA]));
        $this->assertTrue($this->allows($full, $landlord, 'voidInvoice', $invoiceA));
        $this->assertTrue($this->allows($full, $landlord, 'view', $leaseA));
        $this->assertFalse($this->allows($full, $landlord, 'create', [ChargeTemplate::class, $leaseB]));
        $this->assertFalse($this->allows($full, $landlord, 'voidInvoice', $invoiceB));
        $this->assertFalse($this->allows($full, $landlord, 'view', $leaseB));

        $this->assertFalse($this->allows($noView, $landlord, 'create', [Invoice::class, $leaseA]));
        $this->assertFalse($this->allows($noView, $landlord, 'view', $leaseA));
        $this->assertFalse($this->allows($viewOnly, $landlord, 'create', [Invoice::class, $leaseA]));
        $this->assertFalse($this->allows($viewOnly, $landlord, 'delete', $templateA));
        $this->assertTrue($this->allows($viewOnly, $landlord, 'view', $leaseA));
    }

    public function test_another_landlord_is_denied(): void
    {
        [, , $leaseA] = $this->portfolio();
        $other = $this->createLandlord();

        $this->assertFalse($this->allows($other->owner, $other, 'create', [Invoice::class, $leaseA]));
        $this->assertFalse($this->allows($other->owner, $other, 'view', $leaseA));
    }
}
```

Create `tests/Feature/Payments/PaymentPolicyTest.php`:

```php
<?php

namespace Tests\Feature\Payments;

use App\Models\User;
use App\Modules\Payments\Actions\RecordOfflinePayment;
use App\Modules\Payments\Models\Payment;
use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\ManagerScope;
use App\Modules\Portfolio\Models\Landlord;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\Concerns\CreatesLandlords;
use Tests\Concerns\CreatesManagers;
use Tests\TestCase;

class PaymentPolicyTest extends TestCase
{
    use CreatesLandlords, CreatesManagers, RefreshDatabase;

    private function allows(User $user, Landlord $landlord, string $ability, mixed $arguments): bool
    {
        app(CurrentLandlord::class)->set($landlord);
        app(LandlordAccess::class)->flush();

        return Gate::forUser($user)->allows($ability, $arguments);
    }

    private function payment(Lease $lease): Payment
    {
        return app(RecordOfflinePayment::class)->handle($lease, Money::of(1000, 'NGN'), CarbonImmutable::parse('2027-01-10'), null, null, $lease->tenant->landlord->owner);
    }

    public function test_payment_permissions_follow_scope_and_tenants_view(): void
    {
        $landlord = $this->createLandlord();
        $propertyA = Property::factory()->for($landlord)->create();
        $leaseA = Lease::factory()->for(Unit::factory()->for($propertyA))->create();
        $leaseB = Lease::factory()->for(Unit::factory()->for(Property::factory()->for($landlord)))->create();
        $paymentA = $this->payment($leaseA);
        $paymentB = $this->payment($leaseB);
        $recorder = $this->createManager($landlord, ManagerScope::Selected, [LandlordPermission::TenantsView, LandlordPermission::PaymentsRecordOffline], [$propertyA])->manager;
        $viewer = $this->createManager($landlord, ManagerScope::Selected, [LandlordPermission::TenantsView, LandlordPermission::PaymentsView], [$propertyA])->manager;
        $blind = $this->createManager($landlord, ManagerScope::All, [LandlordPermission::PaymentsView, LandlordPermission::PaymentsRecordOffline])->manager;

        foreach (['viewAny' => Payment::class, 'view' => $paymentB, 'reverse' => $paymentB] as $ability => $argument) {
            $this->assertTrue($this->allows($landlord->owner, $landlord, $ability, $argument), "owner {$ability}");
        }
        $this->assertTrue($this->allows($landlord->owner, $landlord, 'create', [Payment::class, $leaseB]));

        $this->assertTrue($this->allows($recorder, $landlord, 'create', [Payment::class, $leaseA]));
        $this->assertTrue($this->allows($recorder, $landlord, 'reverse', $paymentA));
        $this->assertFalse($this->allows($recorder, $landlord, 'create', [Payment::class, $leaseB]));
        $this->assertFalse($this->allows($recorder, $landlord, 'reverse', $paymentB));
        $this->assertFalse($this->allows($recorder, $landlord, 'viewAny', Payment::class));

        $this->assertTrue($this->allows($viewer, $landlord, 'viewAny', Payment::class));
        $this->assertTrue($this->allows($viewer, $landlord, 'view', $paymentA));
        $this->assertFalse($this->allows($viewer, $landlord, 'view', $paymentB));
        $this->assertFalse($this->allows($viewer, $landlord, 'reverse', $paymentA));

        $this->assertFalse($this->allows($blind, $landlord, 'viewAny', Payment::class));
        $this->assertFalse($this->allows($blind, $landlord, 'create', [Payment::class, $leaseA]));

        $other = $this->createLandlord();
        $this->assertFalse($this->allows($other->owner, $other, 'view', $paymentA));
        $this->assertFalse($this->allows($other->owner, $other, 'create', [Payment::class, $leaseA]));
    }
}
```

In `tests/Feature/Portfolio/ManagerManagementTest.php`:
- `payments.view` is now assignable; use the still-unassignable `reports.view` instead:

```bash
sed -i '' "s/'payments\.view'/'reports.view'/g" tests/Feature/Portfolio/ManagerManagementTest.php
sed -i '' 's/Tenant and lease actions need "View tenants"\./Tenant, lease, charge and payment actions need "View tenants"./g' tests/Feature/Portfolio/ManagerManagementTest.php
```

- add this test method:

```php
    public function test_money_permissions_are_assignable_and_need_tenants_view(): void
    {
        $landlord = $this->createLandlord();
        $assignment = $this->createManager($landlord);

        foreach (['charges.manage', 'payments.view', 'payments.record_offline'] as $dependent) {
            $this->actingAs($landlord->owner)->put(route('managers.update', $assignment), ['scope' => 'all', 'permissions' => [$dependent]])
                ->assertSessionHasErrors(['permissions' => 'Tenant, lease, charge and payment actions need "View tenants".']);
        }

        $granted = ['tenants.view', 'charges.manage', 'payments.view', 'payments.record_offline'];
        $this->actingAs($landlord->owner)->put(route('managers.update', $assignment), ['scope' => 'all', 'permissions' => $granted])
            ->assertSessionHasNoErrors();

        $this->assertEqualsCanonicalizing($granted, $assignment->fresh()?->permissions);
    }
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test --env=testing tests/Feature/Billing/BillingPolicyTest.php tests/Feature/Payments/PaymentPolicyTest.php tests/Feature/Portfolio/ManagerManagementTest.php`
Expected: FAIL (no policies; new permissions not assignable; old message).

- [ ] **Step 3: Permissions**

In `app/Modules/Portfolio/Enums/LandlordPermission.php` replace `assignable()` and add `needsTenantsView()`:

```php
    /**
     * Permissions an owner can grant to a manager today. reports.view arrives with a later phase.
     *
     * @return list<self>
     */
    public static function assignable(): array
    {
        return [
            self::PropertiesManage,
            self::TenantsView,
            self::TenantsCreate,
            self::TenantsEdit,
            self::LeasesManage,
            self::ChargesManage,
            self::PaymentsView,
            self::PaymentsRecordOffline,
        ];
    }

    /**
     * Powers that show tenant details, so granting them requires tenants.view.
     */
    public function needsTenantsView(): bool
    {
        return in_array($this, [
            self::TenantsCreate,
            self::TenantsEdit,
            self::LeasesManage,
            self::ChargesManage,
            self::PaymentsView,
            self::PaymentsRecordOffline,
        ], true);
    }
```

In `app/Modules/Portfolio/Http/Requests/ManagerAccessRequest.php` replace the `permissions` closure body:

```php
                function (string $attribute, mixed $value, Closure $fail): void {
                    $values = is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
                    $needsView = array_filter(
                        $values,
                        fn (string $permission) => LandlordPermission::tryFrom($permission)?->needsTenantsView() ?? false,
                    ) !== [];

                    if ($needsView && ! in_array(LandlordPermission::TenantsView->value, $values, true)) {
                        $fail('Tenant, lease, charge and payment actions need "View tenants".');
                    }
                },
```

In `resources/js/components/manager-access-fields.tsx`:

```tsx
const NEEDS_TENANTS_VIEW = [
    'tenants.create',
    'tenants.edit',
    'leases.manage',
    'charges.manage',
    'payments.view',
    'payments.record_offline',
];
```

change the comment to `// Mirrors the server rule: tenant, lease, charge and payment actions need View tenants.` and the hint paragraph text to `Add, edit, lease, charge and payment actions need View tenants.`

- [ ] **Step 4: Policies**

In `app/Modules/Tenancy/Policies/LeasePolicy.php` add:

```php
    /**
     * The lease account page shows the tenant, so tenants.view is required.
     */
    public function view(User $user, Lease $lease): bool
    {
        $scope = $this->access->forUser($user);

        return $scope !== null
            && $scope->grants(LandlordPermission::TenantsView)
            && $scope->includes($lease->landlord_id, $lease->unit->property_id);
    }
```

`app/Modules/Billing/Policies/LeaseCharges.php`:

```php
<?php

namespace App\Modules\Billing\Policies;

use App\Models\User;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Tenancy\Models\Lease;

/**
 * Shared rule: charges on a lease need tenants.view and charges.manage on the lease's property.
 */
final class LeaseCharges
{
    public function __construct(private readonly LandlordAccess $access) {}

    public function allowed(User $user, Lease $lease): bool
    {
        $propertyId = $lease->unit->property_id;

        return $this->access->allows($user, $lease->landlord_id, LandlordPermission::TenantsView, $propertyId)
            && $this->access->allows($user, $lease->landlord_id, LandlordPermission::ChargesManage, $propertyId);
    }
}
```

`app/Modules/Billing/Policies/ChargeTemplatePolicy.php`:

```php
<?php

namespace App\Modules\Billing\Policies;

use App\Models\User;
use App\Modules\Billing\Models\ChargeTemplate;
use App\Modules\Tenancy\Models\Lease;

class ChargeTemplatePolicy
{
    public function __construct(private readonly LeaseCharges $charges) {}

    public function create(User $user, Lease $lease): bool
    {
        return ! $lease->isCancelled() && $this->charges->allowed($user, $lease);
    }

    public function update(User $user, ChargeTemplate $template): bool
    {
        return $this->charges->allowed($user, $template->lease);
    }

    public function delete(User $user, ChargeTemplate $template): bool
    {
        return $this->charges->allowed($user, $template->lease);
    }
}
```

`app/Modules/Billing/Policies/InvoicePolicy.php`:

```php
<?php

namespace App\Modules\Billing\Policies;

use App\Models\User;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Tenancy\Models\Lease;

class InvoicePolicy
{
    public function __construct(private readonly LeaseCharges $charges) {}

    /**
     * Add a one-off charge (a standalone invoice) to the lease.
     */
    public function create(User $user, Lease $lease): bool
    {
        return ! $lease->isCancelled() && $this->charges->allowed($user, $lease);
    }

    public function voidInvoice(User $user, Invoice $invoice): bool
    {
        return $this->charges->allowed($user, $invoice->lease);
    }
}
```

`app/Modules/Payments/Policies/PaymentPolicy.php`:

```php
<?php

namespace App\Modules\Payments\Policies;

use App\Models\User;
use App\Modules\Payments\Models\Payment;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Tenancy\Models\Lease;

/**
 * Payments show the tenant, so every ability also needs tenants.view.
 */
class PaymentPolicy
{
    public function __construct(private readonly LandlordAccess $access) {}

    public function viewAny(User $user): bool
    {
        $scope = $this->access->forUser($user);

        return $scope !== null
            && $scope->grants(LandlordPermission::TenantsView)
            && $scope->grants(LandlordPermission::PaymentsView);
    }

    public function view(User $user, Payment $payment): bool
    {
        return $this->onLease($user, $payment->lease, LandlordPermission::PaymentsView);
    }

    /**
     * A cancelled (zero-length) lease takes no payments.
     */
    public function create(User $user, Lease $lease): bool
    {
        return ! $lease->isCancelled() && $this->onLease($user, $lease, LandlordPermission::PaymentsRecordOffline);
    }

    public function reverse(User $user, Payment $payment): bool
    {
        return $this->onLease($user, $payment->lease, LandlordPermission::PaymentsRecordOffline);
    }

    private function onLease(User $user, Lease $lease, LandlordPermission $permission): bool
    {
        $propertyId = $lease->unit->property_id;

        return $this->access->allows($user, $lease->landlord_id, LandlordPermission::TenantsView, $propertyId)
            && $this->access->allows($user, $lease->landlord_id, $permission, $propertyId);
    }
}
```

Register them. `app/Modules/Billing/BillingServiceProvider.php`:

```php
<?php

namespace App\Modules\Billing;

use App\Modules\Billing\Console\GenerateInvoicesCommand;
use App\Modules\Billing\Listeners\GenerateInvoicesForNewLease;
use App\Modules\Billing\Models\ChargeTemplate;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Policies\ChargeTemplatePolicy;
use App\Modules\Billing\Policies\InvoicePolicy;
use App\Modules\Tenancy\Events\LeaseCreated;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class BillingServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Stable alias for append-only journals.reference_type (never a class name).
        Relation::morphMap(['invoice' => Invoice::class]);

        Gate::policy(Invoice::class, InvoicePolicy::class);
        Gate::policy(ChargeTemplate::class, ChargeTemplatePolicy::class);

        Event::listen(LeaseCreated::class, GenerateInvoicesForNewLease::class);

        if ($this->app->runningInConsole()) {
            $this->commands([GenerateInvoicesCommand::class]);
        }
    }
}
```

`app/Modules/Payments/PaymentsServiceProvider.php`:

```php
<?php

namespace App\Modules\Payments;

use App\Modules\Billing\Events\InvoicesIssued;
use App\Modules\Payments\Listeners\AllocateAfterInvoicesIssued;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Policies\PaymentPolicy;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class PaymentsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Gate::policy(Payment::class, PaymentPolicy::class);

        // Stable alias for append-only journals.reference_type (never a class name).
        Relation::morphMap(['payment' => Payment::class]);

        Event::listen(InvoicesIssued::class, AllocateAfterInvoicesIssued::class);
    }
}
```

- [ ] **Step 5: Run tests to verify they pass**

Run: `php artisan test --env=testing tests/Feature/Billing tests/Feature/Payments tests/Feature/Portfolio tests/Feature/Tenancy`
Expected: PASS.

- [ ] **Step 6: Frontend check, full suite, lint, analyse, commit**

```bash
npx tsc --noEmit
npx vp check resources/js/components/manager-access-fields.tsx
php artisan test --env=testing
vendor/bin/pint --dirty
vendor/bin/phpstan analyse --memory-limit=1G
git add app/Modules resources/js/components/manager-access-fields.tsx tests/Feature
git commit -m "feat(access): charges and payments permissions with scope-aware policies"
```

---

### Task 8: Billing HTTP (dues templates, one-off charges, void)

**Files:**
- Create: `app/Modules/Billing/routes.php`, `app/Modules/Billing/Http/Controllers/ChargeTemplateController.php`, `app/Modules/Billing/Http/Controllers/InvoiceController.php`, `app/Modules/Billing/Http/Requests/ChargeTemplateRequest.php`, `app/Modules/Billing/Http/Requests/OneOffChargeRequest.php`, `tests/Feature/Billing/ChargeTemplateHttpTest.php`, `tests/Feature/Billing/InvoiceHttpTest.php`
- Modify: `app/Modules/Billing/BillingServiceProvider.php`, `tests/Feature/RouteInventoryTest.php`
- Test: `tests/Feature/Billing`, `tests/Feature/RouteInventoryTest.php`

**Interfaces:**
- Consumes: `ChargeTemplatePolicy`, `InvoicePolicy`, `ChargeTemplate::newFor()`, `CreateOneOffCharge`, `VoidInvoice`, `InvoiceNotVoidableException`, `MoneyAmount`, `AuditLogger::record()`, `PortfolioServiceProvider::LANDLORD_MIDDLEWARE`.
- Produces routes (all behind the landlord stack; all redirect `back()` with a toast):
  - `POST leases/{lease}/charge-templates` `charge-templates.store` (`name`, `amount`)
  - `PUT charge-templates/{chargeTemplate}` `charge-templates.update` (`name`, `amount`, `active` 0/1)
  - `DELETE charge-templates/{chargeTemplate}` `charge-templates.destroy`
  - `POST leases/{lease}/invoices` `invoices.store` (`name`, `amount`, optional `due_on`, default today, required `idempotency_key` UUID; a repeated key redirects back with toast `Charge already added.` and writes nothing; a key used on another lease is an `idempotency_key` error via `App\Support\IdempotencyKeyConflict`)
  - `POST invoices/{invoice}/void` `invoices.mark-void` (errors under key `invoice`)

- [ ] **Step 1: Write the failing tests**

Create `tests/Feature/Billing/ChargeTemplateHttpTest.php`:

```php
<?php

namespace Tests\Feature\Billing;

use App\Modules\Admin\Models\AuditLog;
use App\Modules\Billing\Models\ChargeTemplate;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\ManagerScope;
use App\Modules\Portfolio\Models\Landlord;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesLandlords;
use Tests\Concerns\CreatesManagers;
use Tests\TestCase;

class ChargeTemplateHttpTest extends TestCase
{
    use CreatesLandlords, CreatesManagers, RefreshDatabase;

    /**
     * @return array{Landlord, Property, Lease, Lease}
     */
    private function portfolio(): array
    {
        $landlord = $this->createLandlord();
        $propertyA = Property::factory()->for($landlord)->create();
        $leaseA = Lease::factory()->for(Unit::factory()->for($propertyA))->create();
        $leaseB = Lease::factory()->for(Unit::factory()->for(Property::factory()->for($landlord)))->create();

        return [$landlord, $propertyA, $leaseA, $leaseB];
    }

    public function test_owner_adds_updates_and_removes_dues(): void
    {
        [$landlord, , $lease] = $this->portfolio();
        $owner = $landlord->owner;

        $this->actingAs($owner)->post(route('charge-templates.store', $lease), ['name' => 'Service charge', 'amount' => '5,000'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $template = ChargeTemplate::query()->firstOrFail();
        $this->assertSame(500000, $template->amount->amount);
        $this->assertSame($lease->landlord_id, $template->landlord_id);
        $this->assertTrue($template->active);
        $log = AuditLog::query()->where('action', 'charge_template.created')->firstOrFail();
        $this->assertSame($owner->id, $log->actor_user_id);
        $this->assertSame($landlord->id, $log->landlord_id);

        $this->actingAs($owner)->put(route('charge-templates.update', $template), ['name' => 'Estate dues', 'amount' => '6,000', 'active' => '0'])
            ->assertSessionHasNoErrors();
        $template->refresh();
        $this->assertSame('Estate dues', $template->name);
        $this->assertSame(600000, $template->amount->amount);
        $this->assertFalse($template->active);

        $this->actingAs($owner)->delete(route('charge-templates.destroy', $template))->assertSessionHasNoErrors();
        $this->assertModelMissing($template);
        $this->assertTrue(AuditLog::query()->where('action', 'charge_template.deleted')->exists());
    }

    public function test_validation(): void
    {
        [$landlord, , $lease] = $this->portfolio();

        $this->actingAs($landlord->owner)->post(route('charge-templates.store', $lease), ['name' => '', 'amount' => '1,000,000,000,000'])
            ->assertSessionHasErrors(['name', 'amount' => 'Amount cannot be more than ₦999,999,999,999.99.']);
        $this->actingAs($landlord->owner)->post(route('charge-templates.store', $lease), ['name' => 'X', 'amount' => '0'])
            ->assertSessionHasErrors(['amount' => 'Amount must be more than zero.']);
        $this->assertSame(0, ChargeTemplate::count());
    }

    public function test_managers_need_permission_and_scope_before_validation(): void
    {
        [$landlord, $propertyA, $leaseA, $leaseB] = $this->portfolio();
        $viewer = $this->createManager($landlord, ManagerScope::All, [LandlordPermission::TenantsView])->manager;
        $charges = $this->createManager($landlord, ManagerScope::Selected, [LandlordPermission::TenantsView, LandlordPermission::ChargesManage], [$propertyA])->manager;
        $templateB = ChargeTemplate::newFor($leaseB, 'Service', Money::of(100, 'NGN'));

        $this->actingAs($viewer)->post(route('charge-templates.store', $leaseA), ['amount' => 'x'])->assertForbidden();
        $this->actingAs($charges)->post(route('charge-templates.store', $leaseB), ['amount' => 'x'])->assertForbidden();
        $this->actingAs($charges)->put(route('charge-templates.update', $templateB), ['name' => 'Y', 'amount' => '1'])->assertForbidden();
        $this->actingAs($charges)->delete(route('charge-templates.destroy', $templateB))->assertForbidden();

        $this->actingAs($charges)->post(route('charge-templates.store', $leaseA), ['name' => 'Water', 'amount' => '1,500'])
            ->assertSessionHasNoErrors();

        $log = AuditLog::query()->where('action', 'charge_template.created')->firstOrFail();
        $this->assertSame($charges->id, $log->actor_user_id);
        $this->assertSame($landlord->id, $log->landlord_id);
    }
}
```

Create `tests/Feature/Billing/InvoiceHttpTest.php`:

```php
<?php

namespace Tests\Feature\Billing;

use App\Modules\Admin\Models\AuditLog;
use App\Modules\Billing\Actions\GenerateInvoices;
use App\Modules\Billing\Enums\InvoiceKind;
use App\Modules\Billing\Enums\InvoiceStatus;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Payments\Actions\RecordOfflinePayment;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\ManagerScope;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesLandlords;
use Tests\Concerns\CreatesManagers;
use Tests\TestCase;

class InvoiceHttpTest extends TestCase
{
    use CreatesLandlords, CreatesManagers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-15 10:00:00', 'Africa/Lagos'));
    }

    private function lease(): Lease
    {
        $landlord = $this->createLandlord();

        return Lease::factory()->for(Unit::factory()->for(Property::factory()->for($landlord)))->create();
    }

    public function test_owner_adds_a_one_off_charge(): void
    {
        $lease = $this->lease();
        $owner = $lease->tenant->landlord->owner;

        $this->actingAs($owner)->post(route('invoices.store', $lease), ['name' => 'Repair', 'amount' => '2,500', 'due_on' => '2027-02-01', 'idempotency_key' => (string) Str::uuid()])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($owner)->post(route('invoices.store', $lease), ['name' => 'Key', 'amount' => '1,000', 'idempotency_key' => (string) Str::uuid()])
            ->assertSessionHasNoErrors();

        $repair = Invoice::query()->where('due_on', '2027-02-01')->firstOrFail();
        $this->assertSame(InvoiceKind::OneOff, $repair->kind);
        $this->assertSame(250000, $repair->total->amount);
        $this->assertTrue(Invoice::query()->where('due_on', '2027-01-15')->exists());
        $this->assertSame(2, AuditLog::query()->where('action', 'invoice.one_off_created')->count());

        $this->actingAs($owner)->post(route('invoices.store', $lease), ['name' => 'Bad', 'amount' => 'abc', 'due_on' => 'tomorrow'])
            ->assertSessionHasErrors(['amount', 'due_on', 'idempotency_key']);
    }

    public function test_double_submit_with_the_same_key_adds_one_charge(): void
    {
        $lease = $this->lease();
        $owner = $lease->tenant->landlord->owner;
        $payload = ['name' => 'Repair', 'amount' => '2,500', 'idempotency_key' => (string) Str::uuid()];

        $this->actingAs($owner)->post(route('invoices.store', $lease), $payload)->assertSessionHasNoErrors();
        $this->actingAs($owner)->post(route('invoices.store', $lease), $payload)->assertSessionHasNoErrors();

        $this->assertSame(1, Invoice::query()->where('kind', InvoiceKind::OneOff->value)->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'invoice.one_off_created')->count());

        $other = Lease::factory()->for(Unit::factory()->for(Property::factory()->for($lease->tenant->landlord)))->create();
        $this->actingAs($owner)->post(route('invoices.store', $other), $payload)
            ->assertSessionHasErrors(['idempotency_key' => 'This form was already used for another lease. Reload the page and try again.']);
    }

    public function test_owner_voids_an_unpaid_invoice_but_not_a_paid_one(): void
    {
        $lease = $this->lease();
        $owner = $lease->tenant->landlord->owner;
        app(GenerateInvoices::class)->handle($lease);
        $rent = Invoice::query()->firstOrFail();
        $this->actingAs($owner)->post(route('invoices.store', $lease), ['name' => 'Repair', 'amount' => '2,500', 'idempotency_key' => (string) Str::uuid()]);
        $repair = Invoice::query()->where('kind', InvoiceKind::OneOff->value)->firstOrFail();
        app(RecordOfflinePayment::class)->handle($lease, Money::of(100, 'NGN'), CarbonImmutable::parse('2027-01-15'), null, null, $owner);

        $this->actingAs($owner)->post(route('invoices.mark-void', $repair))->assertSessionHasNoErrors();
        $this->assertSame(InvoiceStatus::Void, $repair->fresh()?->status);
        $log = AuditLog::query()->where('action', 'invoice.voided')->firstOrFail();
        $this->assertSame(['status' => 'open'], $log->before);

        $this->actingAs($owner)->post(route('invoices.mark-void', $repair))
            ->assertSessionHasErrors(['invoice' => 'This invoice is already void.']);
        $this->actingAs($owner)->post(route('invoices.mark-void', $rent))
            ->assertSessionHasErrors(['invoice' => 'Only invoices with no payments applied can be voided. Reverse the payments first.']);
    }

    public function test_managers_need_charges_manage(): void
    {
        $lease = $this->lease();
        $landlord = $lease->tenant->landlord;
        app(GenerateInvoices::class)->handle($lease);
        $invoice = Invoice::query()->firstOrFail();
        $viewer = $this->createManager($landlord, ManagerScope::All, [LandlordPermission::TenantsView, LandlordPermission::PaymentsView])->manager;
        $charges = $this->createManager($landlord, ManagerScope::All, [LandlordPermission::TenantsView, LandlordPermission::ChargesManage])->manager;

        $this->actingAs($viewer)->post(route('invoices.store', $lease), ['amount' => 'x'])->assertForbidden();
        $this->actingAs($viewer)->post(route('invoices.mark-void', $invoice))->assertForbidden();
        $this->actingAs($charges)->post(route('invoices.mark-void', $invoice))->assertSessionHasNoErrors();

        $this->assertSame($charges->id, AuditLog::query()->where('action', 'invoice.voided')->firstOrFail()->actor_user_id);
    }
}
```

In `tests/Feature/RouteInventoryTest.php`:
- add `use Illuminate\Support\Str;` and the constant:

```php
    /** Modules whose controllers must sit behind the landlord stack unless listed in OUTSIDE_LANDLORD_CONTEXT. */
    private const MODULE_PREFIXES = ['App\\Modules\\Portfolio\\', 'App\\Modules\\Tenancy\\', 'App\\Modules\\Billing\\', 'App\\Modules\\Payments\\'];
```

- in `test_landlord_module_routes_carry_the_full_middleware_stack` replace the skip condition with:

```php
            if ($controller === null || ! Str::startsWith($controller, self::MODULE_PREFIXES)) {
                continue;
            }
```

- add:

```php
    public function test_phase_3a_routes_exist_with_their_guards(): void
    {
        $landlordStack = ['auth', 'phone.verified', 'active.role:landlord,manager', 'landlord.context'];
        $expected = [
            'charge-templates.store' => $landlordStack,
            'charge-templates.update' => $landlordStack,
            'charge-templates.destroy' => $landlordStack,
            'invoices.store' => $landlordStack,
            'invoices.mark-void' => $landlordStack,
        ];

        foreach ($expected as $name => $middleware) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, "Route [{$name}] is missing");

            foreach ($middleware as $required) {
                $this->assertContains($required, $route->gatherMiddleware(), "{$name} is missing {$required}");
            }
        }
    }
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test --env=testing tests/Feature/Billing tests/Feature/RouteInventoryTest.php`
Expected: FAIL (routes not defined).

- [ ] **Step 3: Requests**

`app/Modules/Billing/Http/Requests/ChargeTemplateRequest.php`:

```php
<?php

namespace App\Modules\Billing\Http\Requests;

use App\Modules\Billing\Models\ChargeTemplate;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Rules\MoneyAmount;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class ChargeTemplateRequest extends FormRequest
{
    /**
     * Authorize before validation: update when a template is in the route, else create on the lease.
     */
    public function authorize(): bool
    {
        $template = $this->route('chargeTemplate');

        if ($template instanceof ChargeTemplate) {
            return Gate::allows('update', $template);
        }

        $lease = $this->route('lease');

        return $lease instanceof Lease && Gate::allows('create', [ChargeTemplate::class, $lease]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'amount' => ['required', 'string', new MoneyAmount],
            'active' => ['sometimes', 'boolean'],
        ];
    }
}
```

`app/Modules/Billing/Http/Requests/OneOffChargeRequest.php`:

```php
<?php

namespace App\Modules\Billing\Http\Requests;

use App\Modules\Billing\Models\Invoice;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Rules\MoneyAmount;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class OneOffChargeRequest extends FormRequest
{
    public function authorize(): bool
    {
        $lease = $this->route('lease');

        return $lease instanceof Lease && Gate::allows('create', [Invoice::class, $lease]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'amount' => ['required', 'string', new MoneyAmount],
            'due_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2100-12-31'],
            'idempotency_key' => ['required', 'uuid'],
        ];
    }
}
```

- [ ] **Step 4: Controllers**

`app/Modules/Billing/Http/Controllers/ChargeTemplateController.php`:

```php
<?php

namespace App\Modules\Billing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Admin\Audit\AuditLogger;
use App\Modules\Billing\Http\Requests\ChargeTemplateRequest;
use App\Modules\Billing\Models\ChargeTemplate;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * Recurring dues on a lease. Audited for owners and managers alike (money settings).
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

        $before = $this->auditable($chargeTemplate);

        $chargeTemplate->fill([
            'name' => (string) $request->validated('name'),
            'amount' => Money::fromDecimal((string) $request->validated('amount'), $chargeTemplate->amount->currency),
            'active' => $request->boolean('active', $chargeTemplate->active),
        ])->save();

        $this->audit->record('charge_template.updated', $chargeTemplate, $before, $this->auditable($chargeTemplate), $chargeTemplate->landlord_id);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Dues updated.']);

        return back();
    }

    public function destroy(ChargeTemplate $chargeTemplate): RedirectResponse
    {
        Gate::authorize('delete', $chargeTemplate);

        $before = $this->auditable($chargeTemplate);
        $chargeTemplate->delete();

        $this->audit->record('charge_template.deleted', $chargeTemplate, $before, landlordId: $chargeTemplate->landlord_id);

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
```

`app/Modules/Billing/Http/Controllers/InvoiceController.php`:

```php
<?php

namespace App\Modules\Billing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Admin\Audit\AuditLogger;
use App\Modules\Billing\Actions\CreateOneOffCharge;
use App\Modules\Billing\Actions\VoidInvoice;
use App\Modules\Billing\Exceptions\InvoiceNotVoidableException;
use App\Modules\Billing\Http\Requests\OneOffChargeRequest;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Tenancy\Models\Lease;
use App\Support\BusinessDate;
use App\Support\IdempotencyKeyConflict;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

class InvoiceController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function store(OneOffChargeRequest $request, Lease $lease, CreateOneOffCharge $createCharge): RedirectResponse
    {
        Gate::authorize('create', [Invoice::class, $lease]);

        $dueOn = $request->validated('due_on');

        try {
            $invoice = $createCharge->handle(
                $lease,
                (string) $request->validated('name'),
                Money::fromDecimal((string) $request->validated('amount'), $lease->rent->currency),
                is_string($dueOn) ? CarbonImmutable::parse($dueOn) : BusinessDate::today(),
                (string) $request->validated('idempotency_key'),
            );
        } catch (IdempotencyKeyConflict $e) {
            return back()->withErrors(['idempotency_key' => $e->getMessage()]);
        }

        if (! $invoice->wasRecentlyCreated) {
            Inertia::flash('toast', ['type' => 'success', 'message' => 'Charge already added.']);

            return back();
        }

        $this->audit->record('invoice.one_off_created', $invoice, after: [
            'lease_id' => $lease->id,
            'name' => (string) $request->validated('name'),
            'total' => $invoice->total->amount,
            'currency' => $invoice->total->currency,
            'due_on' => $invoice->due_on->toDateString(),
        ], landlordId: $lease->landlord_id);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Charge added.']);

        return back();
    }

    public function markVoid(Request $request, Invoice $invoice, VoidInvoice $voidInvoice): RedirectResponse
    {
        Gate::authorize('voidInvoice', $invoice);

        /** @var User $user */
        $user = $request->user();
        $before = ['status' => $invoice->status->value];

        try {
            $invoice = $voidInvoice->handle($invoice, $user);
        } catch (InvoiceNotVoidableException $e) {
            return back()->withErrors(['invoice' => $e->getMessage()]);
        }

        $this->audit->record('invoice.voided', $invoice, $before, [
            'status' => $invoice->status->value,
            'total' => $invoice->total->amount,
        ], $invoice->landlord_id);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Invoice voided.']);

        return back();
    }
}
```

- [ ] **Step 5: Routes**

`app/Modules/Billing/routes.php`:

```php
<?php

use App\Modules\Billing\Http\Controllers\ChargeTemplateController;
use App\Modules\Billing\Http\Controllers\InvoiceController;
use Illuminate\Support\Facades\Route;

// Landlord-context routes. The provider wraps this file in the landlord middleware stack.
Route::post('leases/{lease}/charge-templates', [ChargeTemplateController::class, 'store'])
    ->whereNumber('lease')
    ->name('charge-templates.store');
Route::put('charge-templates/{chargeTemplate}', [ChargeTemplateController::class, 'update'])->name('charge-templates.update');
Route::delete('charge-templates/{chargeTemplate}', [ChargeTemplateController::class, 'destroy'])->name('charge-templates.destroy');

Route::post('leases/{lease}/invoices', [InvoiceController::class, 'store'])
    ->whereNumber('lease')
    ->name('invoices.store');
// "void" is a JS reserved word, so the route name avoids it for Wayfinder.
Route::post('invoices/{invoice}/void', [InvoiceController::class, 'markVoid'])->name('invoices.mark-void');
```

In `app/Modules/Billing/BillingServiceProvider.php` add `use App\Modules\Portfolio\PortfolioServiceProvider;` and `use Illuminate\Support\Facades\Route;`, and at the end of `boot()`:

```php
        Route::middleware(PortfolioServiceProvider::LANDLORD_MIDDLEWARE)->group(__DIR__.'/routes.php');
```

- [ ] **Step 6: Run tests to verify they pass**

Run: `php artisan test --env=testing tests/Feature/Billing tests/Feature/RouteInventoryTest.php`
Expected: PASS.

- [ ] **Step 7: Wayfinder, full suite, lint, analyse, commit**

```bash
php artisan wayfinder:generate --with-form
php artisan test --env=testing
vendor/bin/pint --dirty
vendor/bin/phpstan analyse --memory-limit=1G
git add app/Modules/Billing tests/Feature/Billing tests/Feature/RouteInventoryTest.php
git commit -m "feat(billing): HTTP endpoints for dues, one-off charges and voiding"
```

---

### Task 9: Payments HTTP (record, reverse, proof download)

**Files:**
- Create: `app/Modules/Payments/routes.php`, `app/Modules/Payments/Http/Controllers/PaymentController.php`, `app/Modules/Payments/Http/Requests/RecordPaymentRequest.php`, `app/Modules/Payments/Http/Requests/ReversePaymentRequest.php`, `tests/Feature/Payments/PaymentHttpTest.php`
- Modify: `app/Modules/Payments/PaymentsServiceProvider.php`, `tests/Feature/RouteInventoryTest.php`
- Test: `tests/Feature/Payments/PaymentHttpTest.php`, `tests/Feature/RouteInventoryTest.php`

**Interfaces:**
- Consumes: `PaymentPolicy`, `RecordOfflinePayment` (+ `PROOF_DISK`), `ReversePayment`, `PaymentNotReversibleException`, `MoneyAmount`, `AuditLogger`, `BusinessDate`.
- Produces routes (landlord stack):
  - `POST leases/{lease}/payments` `payments.store` (`amount`, `paid_on` <= today, optional `note` <= 500, optional `proof` jpg/jpeg/png/pdf <= 5 MB, required `idempotency_key` UUID; a repeated key redirects back with toast `Payment already recorded.` and writes nothing; a key used on another lease is an `idempotency_key` error via `App\Support\IdempotencyKeyConflict`), `throttle:30,1`
  - `POST payments/{payment}/reverse` `payments.reverse` (`reason` required <= 500; errors under `reason` or `payment`)
  - `GET payments/{payment}/proof` `payments.proof` (download; policy `view`; 404 when no file)

- [ ] **Step 1: Write the failing tests**

Create `tests/Feature/Payments/PaymentHttpTest.php`:

```php
<?php

namespace Tests\Feature\Payments;

use App\Modules\Admin\Models\AuditLog;
use App\Modules\Payments\Actions\RecordOfflinePayment;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\ManagerScope;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesLandlords;
use Tests\Concerns\CreatesManagers;
use Tests\TestCase;

class PaymentHttpTest extends TestCase
{
    use CreatesLandlords, CreatesManagers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-15 10:00:00', 'Africa/Lagos'));
        Storage::fake('local');
    }

    private function lease(?Property $property = null): Lease
    {
        $property ??= Property::factory()->for($this->createLandlord())->create();

        return Lease::factory()->for(Unit::factory()->for($property))->create();
    }

    private function payment(Lease $lease, ?UploadedFile $proof = null): Payment
    {
        return app(RecordOfflinePayment::class)->handle($lease, Money::of(1000, 'NGN'), CarbonImmutable::parse('2027-01-10'), null, $proof, $lease->tenant->landlord->owner);
    }

    public function test_owner_records_a_payment_with_proof(): void
    {
        $lease = $this->lease();
        $owner = $lease->tenant->landlord->owner;

        $this->actingAs($owner)->post(route('payments.store', $lease), [
            'amount' => '50,000',
            'paid_on' => '2027-01-14',
            'note' => 'Bank transfer',
            'proof' => UploadedFile::fake()->create('receipt.pdf', 100, 'application/pdf'),
            'idempotency_key' => (string) Str::uuid(),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $payment = Payment::query()->firstOrFail();
        $this->assertSame(5_000_000, $payment->amount->amount);
        $this->assertSame('2027-01-14', $payment->paid_on->toDateString());
        $this->assertSame('Bank transfer', $payment->note);
        $this->assertSame($owner->id, $payment->recorded_by_user_id);
        $this->assertNotNull($payment->proof_path);
        Storage::disk('local')->assertExists($payment->proof_path);
        $log = AuditLog::query()->where('action', 'payment.recorded')->firstOrFail();
        $this->assertSame($lease->landlord_id, $log->landlord_id);
        $this->assertSame(5_000_000, $log->after['amount'] ?? null);
    }

    public function test_validation(): void
    {
        $lease = $this->lease();
        $owner = $lease->tenant->landlord->owner;

        $this->actingAs($owner)->post(route('payments.store', $lease), ['amount' => '1,000', 'paid_on' => '2027-01-16'])
            ->assertSessionHasErrors(['paid_on' => 'The payment date cannot be in the future.']);
        $this->actingAs($owner)->post(route('payments.store', $lease), ['amount' => '1000000000000', 'paid_on' => '2027-01-15'])
            ->assertSessionHasErrors(['amount' => 'Amount cannot be more than ₦999,999,999,999.99.']);
        $this->actingAs($owner)->post(route('payments.store', $lease), [
            'amount' => '1', 'paid_on' => '2027-01-15', 'proof' => UploadedFile::fake()->create('notes.txt', 1, 'text/plain'),
        ])->assertSessionHasErrors(['proof' => 'Upload a JPG, PNG or PDF.']);
        $this->actingAs($owner)->post(route('payments.store', $lease), [
            'amount' => '1', 'paid_on' => '2027-01-15', 'proof' => UploadedFile::fake()->create('big.pdf', 6000, 'application/pdf'),
        ])->assertSessionHasErrors(['proof' => 'The proof file must be 5 MB or smaller.']);

        $this->assertSame(0, Payment::count());
    }

    public function test_reversal_needs_a_reason_and_happens_once(): void
    {
        $lease = $this->lease();
        $owner = $lease->tenant->landlord->owner;
        $payment = $this->payment($lease);

        $this->actingAs($owner)->post(route('payments.reverse', $payment), ['reason' => ''])
            ->assertSessionHasErrors(['reason' => 'Say why this payment is being reversed.']);
        $this->actingAs($owner)->post(route('payments.reverse', $payment), ['reason' => 'Recorded twice'])
            ->assertSessionHasNoErrors();
        $this->actingAs($owner)->post(route('payments.reverse', $payment), ['reason' => 'Again'])
            ->assertSessionHasErrors(['payment' => 'This payment has already been reversed.']);

        $this->assertSame(PaymentStatus::Reversed, $payment->fresh()?->status);
        $log = AuditLog::query()->where('action', 'payment.reversed')->firstOrFail();
        $this->assertSame('Recorded twice', $log->after['reason'] ?? null);
    }

    public function test_double_submit_with_the_same_key_records_one_payment(): void
    {
        $lease = $this->lease();
        $owner = $lease->tenant->landlord->owner;
        $payload = ['amount' => '1,000', 'paid_on' => '2027-01-15', 'idempotency_key' => (string) Str::uuid()];

        $this->actingAs($owner)->post(route('payments.store', $lease), $payload)->assertSessionHasNoErrors();
        $this->actingAs($owner)->post(route('payments.store', $lease), $payload)->assertSessionHasNoErrors();
        $this->actingAs($owner)->post(route('payments.store', $lease), ['amount' => '1,000', 'paid_on' => '2027-01-15'])
            ->assertSessionHasErrors('idempotency_key');

        $this->assertSame(1, Payment::count());
        $this->assertSame(1, AuditLog::query()->where('action', 'payment.recorded')->count());

        $other = $this->lease(Property::factory()->for($lease->tenant->landlord)->create());
        $this->actingAs($owner)->post(route('payments.store', $other), $payload)
            ->assertSessionHasErrors(['idempotency_key' => 'This form was already used for another lease. Reload the page and try again.']);
        $this->assertSame(1, Payment::count());
    }

    public function test_proof_download_is_authorized(): void
    {
        $landlord = $this->createLandlord();
        $propertyA = Property::factory()->for($landlord)->create();
        $lease = $this->lease($propertyA);
        $withProof = $this->payment($lease, UploadedFile::fake()->create('receipt.pdf', 10, 'application/pdf'));
        $withoutProof = $this->payment($lease);
        $viewer = $this->createManager($landlord, ManagerScope::Selected, [LandlordPermission::TenantsView, LandlordPermission::PaymentsView], [$propertyA])->manager;
        $recorderOnly = $this->createManager($landlord, ManagerScope::All, [LandlordPermission::TenantsView, LandlordPermission::PaymentsRecordOffline])->manager;
        $stranger = $this->createLandlord()->owner;

        $this->actingAs($landlord->owner)->get(route('payments.proof', $withProof))
            ->assertOk()->assertDownload("payment-{$withProof->id}-proof.pdf");
        $this->actingAs($viewer)->get(route('payments.proof', $withProof))->assertOk();
        $this->actingAs($recorderOnly)->get(route('payments.proof', $withProof))->assertForbidden();
        $this->actingAs($stranger)->get(route('payments.proof', $withProof))->assertForbidden();
        $this->actingAs($landlord->owner)->get(route('payments.proof', $withoutProof))->assertNotFound();
    }

    public function test_managers_need_record_permission_and_scope_before_validation(): void
    {
        $landlord = $this->createLandlord();
        $propertyA = Property::factory()->for($landlord)->create();
        $leaseA = $this->lease($propertyA);
        $leaseB = $this->lease(Property::factory()->for($landlord)->create());
        $viewer = $this->createManager($landlord, ManagerScope::All, [LandlordPermission::TenantsView, LandlordPermission::PaymentsView])->manager;
        $recorder = $this->createManager($landlord, ManagerScope::Selected, [LandlordPermission::TenantsView, LandlordPermission::PaymentsRecordOffline], [$propertyA])->manager;
        $paymentB = $this->payment($leaseB);

        $this->actingAs($viewer)->post(route('payments.store', $leaseA), ['amount' => 'x'])->assertForbidden();
        $this->actingAs($recorder)->post(route('payments.store', $leaseB), ['amount' => 'x'])->assertForbidden();
        $this->actingAs($recorder)->post(route('payments.reverse', $paymentB), ['reason' => ''])->assertForbidden();

        $this->actingAs($recorder)->post(route('payments.store', $leaseA), ['amount' => '2,000', 'paid_on' => '2027-01-15', 'idempotency_key' => (string) Str::uuid()])
            ->assertSessionHasNoErrors();
        $this->assertSame($recorder->id, AuditLog::query()->where('action', 'payment.recorded')->firstOrFail()->actor_user_id);
    }
}
```

In `tests/Feature/RouteInventoryTest.php` replace `$expected` in `test_phase_3a_routes_exist_with_their_guards` with:

```php
        $expected = [
            'charge-templates.store' => $landlordStack,
            'charge-templates.update' => $landlordStack,
            'charge-templates.destroy' => $landlordStack,
            'invoices.store' => $landlordStack,
            'invoices.mark-void' => $landlordStack,
            'payments.store' => [...$landlordStack, 'throttle:30,1'],
            'payments.reverse' => $landlordStack,
            'payments.proof' => $landlordStack,
        ];
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test --env=testing tests/Feature/Payments/PaymentHttpTest.php tests/Feature/RouteInventoryTest.php`
Expected: FAIL (routes not defined).

- [ ] **Step 3: Requests**

`app/Modules/Payments/Http/Requests/RecordPaymentRequest.php`:

```php
<?php

namespace App\Modules\Payments\Http\Requests;

use App\Modules\Payments\Models\Payment;
use App\Modules\Tenancy\Models\Lease;
use App\Support\BusinessDate;
use App\Support\Rules\MoneyAmount;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;

class RecordPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $lease = $this->route('lease');

        return $lease instanceof Lease && Gate::allows('create', [Payment::class, $lease]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'amount' => ['required', 'string', new MoneyAmount],
            'paid_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:'.BusinessDate::today()->toDateString()],
            'note' => ['nullable', 'string', 'max:500'],
            'proof' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
            'idempotency_key' => ['required', 'uuid'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'paid_on.before_or_equal' => 'The payment date cannot be in the future.',
            'proof.mimes' => 'Upload a JPG, PNG or PDF.',
            'proof.max' => 'The proof file must be 5 MB or smaller.',
        ];
    }

    public function proof(): ?UploadedFile
    {
        $file = $this->file('proof');

        return $file instanceof UploadedFile ? $file : null;
    }

    public function note(): ?string
    {
        $note = $this->validated('note');

        return is_string($note) && trim($note) !== '' ? trim($note) : null;
    }
}
```

`app/Modules/Payments/Http/Requests/ReversePaymentRequest.php`:

```php
<?php

namespace App\Modules\Payments\Http\Requests;

use App\Modules\Payments\Models\Payment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class ReversePaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $payment = $this->route('payment');

        return $payment instanceof Payment && Gate::allows('reverse', $payment);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['reason.required' => 'Say why this payment is being reversed.'];
    }
}
```

- [ ] **Step 4: Controller**

`app/Modules/Payments/Http/Controllers/PaymentController.php`:

```php
<?php

namespace App\Modules\Payments\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Admin\Audit\AuditLogger;
use App\Modules\Payments\Actions\RecordOfflinePayment;
use App\Modules\Payments\Actions\ReversePayment;
use App\Modules\Payments\Exceptions\PaymentNotReversibleException;
use App\Modules\Payments\Http\Requests\RecordPaymentRequest;
use App\Modules\Payments\Http\Requests\ReversePaymentRequest;
use App\Modules\Payments\Models\Payment;
use App\Modules\Tenancy\Models\Lease;
use App\Support\IdempotencyKeyConflict;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Offline payments. Audited for owners and managers alike (money writes).
 */
class PaymentController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function store(RecordPaymentRequest $request, Lease $lease, RecordOfflinePayment $recordPayment): RedirectResponse
    {
        Gate::authorize('create', [Payment::class, $lease]);

        try {
            $payment = $recordPayment->handle(
                $lease,
                Money::fromDecimal((string) $request->validated('amount'), $lease->rent->currency),
                CarbonImmutable::parse((string) $request->validated('paid_on')),
                $request->note(),
                $request->proof(),
                $this->user($request),
                (string) $request->validated('idempotency_key'),
            );
        } catch (IdempotencyKeyConflict $e) {
            return back()->withErrors(['idempotency_key' => $e->getMessage()]);
        }

        if (! $payment->wasRecentlyCreated) {
            Inertia::flash('toast', ['type' => 'success', 'message' => 'Payment already recorded.']);

            return back();
        }

        $this->audit->record('payment.recorded', $payment, after: [
            'lease_id' => $lease->id,
            'amount' => $payment->amount->amount,
            'currency' => $payment->amount->currency,
            'paid_on' => $payment->paid_on->toDateString(),
            'has_proof' => $payment->proof_path !== null,
        ], landlordId: $lease->landlord_id);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Payment recorded.']);

        return back();
    }

    public function reverse(ReversePaymentRequest $request, Payment $payment, ReversePayment $reversePayment): RedirectResponse
    {
        Gate::authorize('reverse', $payment);

        $reason = (string) $request->validated('reason');

        try {
            $payment = $reversePayment->handle($payment, $reason, $this->user($request));
        } catch (PaymentNotReversibleException $e) {
            return back()->withErrors(['payment' => $e->getMessage()]);
        }

        $this->audit->record('payment.reversed', $payment, ['status' => 'succeeded'], [
            'status' => $payment->status->value,
            'amount' => $payment->amount->amount,
            'reason' => $reason,
        ], $payment->landlord_id);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Payment reversed.']);

        return back();
    }

    public function proof(Payment $payment): StreamedResponse
    {
        Gate::authorize('view', $payment);

        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk(RecordOfflinePayment::PROOF_DISK);
        $path = $payment->proof_path;

        abort_if($path === null || ! $disk->exists($path), 404);

        return $disk->download($path, "payment-{$payment->id}-proof.".pathinfo($path, PATHINFO_EXTENSION));
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
```

- [ ] **Step 5: Routes**

`app/Modules/Payments/routes.php`:

```php
<?php

use App\Modules\Payments\Http\Controllers\PaymentController;
use Illuminate\Support\Facades\Route;

// Landlord-context routes. The provider wraps this file in the landlord middleware stack.
Route::post('leases/{lease}/payments', [PaymentController::class, 'store'])
    ->whereNumber('lease')
    ->middleware('throttle:30,1')
    ->name('payments.store');
Route::post('payments/{payment}/reverse', [PaymentController::class, 'reverse'])
    ->whereNumber('payment')
    ->name('payments.reverse');
Route::get('payments/{payment}/proof', [PaymentController::class, 'proof'])
    ->whereNumber('payment')
    ->name('payments.proof');
```

Replace `app/Modules/Payments/PaymentsServiceProvider.php`:

```php
<?php

namespace App\Modules\Payments;

use App\Modules\Billing\Events\InvoicesIssued;
use App\Modules\Payments\Listeners\AllocateAfterInvoicesIssued;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Policies\PaymentPolicy;
use App\Modules\Portfolio\PortfolioServiceProvider;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class PaymentsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Gate::policy(Payment::class, PaymentPolicy::class);

        // Stable alias for append-only journals.reference_type (never a class name).
        Relation::morphMap(['payment' => Payment::class]);

        Event::listen(InvoicesIssued::class, AllocateAfterInvoicesIssued::class);

        Route::middleware(PortfolioServiceProvider::LANDLORD_MIDDLEWARE)->group(__DIR__.'/routes.php');
    }
}
```

- [ ] **Step 6: Run tests to verify they pass**

Run: `php artisan test --env=testing tests/Feature/Payments tests/Feature/RouteInventoryTest.php`
Expected: PASS.

- [ ] **Step 7: Wayfinder, full suite, lint, analyse, commit**

```bash
php artisan wayfinder:generate --with-form
php artisan test --env=testing
vendor/bin/pint --dirty
vendor/bin/phpstan analyse --memory-limit=1G
git add app/Modules/Payments tests/Feature/Payments/PaymentHttpTest.php tests/Feature/RouteInventoryTest.php
git commit -m "feat(payments): record and reverse offline payments, authorized proof download"
```

---

### Task 10: Lease account page and links to it

**Files:**
- Create: `app/Modules/Payments/Presenters/AccountRows.php`, `app/Modules/Payments/Http/Controllers/LeaseAccountController.php`, `resources/js/types/billing.ts`, `resources/js/lib/billing.ts`, `resources/js/components/billing/account-summary.tsx`, `resources/js/components/billing/invoice-list.tsx`, `resources/js/components/billing/payment-list.tsx`, `resources/js/components/billing/record-payment-dialog.tsx`, `resources/js/components/billing/one-off-charge-dialog.tsx`, `resources/js/components/billing/charge-templates.tsx`, `resources/js/pages/leases/show.tsx`, `tests/Feature/Payments/LeaseAccountPageTest.php`
- Modify: `app/Modules/Payments/routes.php`, `app/Modules/Portfolio/Contracts/UnitOccupancy.php`, `app/Modules/Tenancy/Queries/LeaseUnitOccupancy.php`, `app/Modules/Portfolio/Http/Controllers/PropertyController.php`, `resources/js/types/index.ts`, `resources/js/types/portfolio.ts`, `resources/js/pages/properties/show.tsx`, `resources/js/pages/tenants/show.tsx`, `tests/Feature/RouteInventoryTest.php`
- Test: `tests/Feature/Payments/LeaseAccountPageTest.php`

**Interfaces:**
- Consumes: `LeasePolicy::view`, `ChargeTemplatePolicy::create`, `PaymentPolicy::create|viewAny`, `LeaseAccountSummary`, `Invoice`, `Payment`, `ChargeTemplate`, routes `charge-templates.*`, `invoices.*`, `payments.store|reverse|proof`, `ConfirmAction` (with children).
- Produces:
  - `GET leases/{lease}` `leases.show` rendering `leases/show` with props `lease: LeaseDetail`, `account: LeaseAccount | null` (null without `payments.view`, since balance and credit are payment information), `invoices: InvoiceRow[]`, `payments: PaymentRow[] | null` (null without `payments.view`), `templates: ChargeTemplateRow[]`, `today: string`, `can: { manage_charges, record_payment, view_payments }`
  - `AccountRows::invoice(Invoice, bool $canManage): array`, `AccountRows::payment(Payment, bool $internal, bool $canReverse): array`, `AccountRows::template(ChargeTemplate): array` (shared with Task 11 and 12)
  - `UnitOccupancy::activeLeaseIds(array<int,int> $unitIds): array<int,int>`; properties.show unit rows gain `lease_id: int|null` (null without `tenants.view`)
  - TS types `InvoiceStatus`, `InvoiceLineRow`, `InvoiceRow`, `PaymentStatus`, `PaymentRow`, `ChargeTemplateRow`, `LeaseAccount`, `LeaseDetail`; components `AccountSummary({ account, viewer?: 'landlord' | 'tenant' })`, `InvoiceList`, `PaymentList`, `RecordPaymentDialog`, `OneOffChargeDialog`, `ChargeTemplates`; `invoiceStatusVariant`, `paymentStatusVariant`

- [ ] **Step 1: Write the failing tests**

Create `tests/Feature/Payments/LeaseAccountPageTest.php`:

```php
<?php

namespace Tests\Feature\Payments;

use App\Modules\Billing\Actions\GenerateInvoices;
use App\Modules\Billing\Models\ChargeTemplate;
use App\Modules\Payments\Actions\RecordOfflinePayment;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\ManagerScope;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\CreatesLandlords;
use Tests\Concerns\CreatesManagers;
use Tests\TestCase;

class LeaseAccountPageTest extends TestCase
{
    use CreatesLandlords, CreatesManagers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-15 10:00:00', 'Africa/Lagos'));
    }

    public function test_owner_sees_balance_invoices_payments_and_dues(): void
    {
        $landlord = $this->createLandlord();
        $lease = Lease::factory()->for(Unit::factory()->for(Property::factory()->for($landlord)))->create();
        ChargeTemplate::newFor($lease, 'Service', Money::of(500000, 'NGN'));
        app(GenerateInvoices::class)->handle($lease);
        app(RecordOfflinePayment::class)->handle($lease, Money::of(20_000_000, 'NGN'), CarbonImmutable::parse('2027-01-10'), 'Cash', null, $landlord->owner);

        $this->actingAs($landlord->owner)->get(route('leases.show', $lease))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('leases/show')
                ->where('lease.id', $lease->id)
                ->where('lease.tenant.id', $lease->tenant_id)
                ->where('account.balance.amount', 120_500_000 - 20_000_000)
                ->where('account.outstanding.amount', 100_500_000)
                ->where('account.credit.amount', 0)
                ->has('invoices', 1)
                ->has('invoices.0.lines', 2)
                ->where('invoices.0.status', 'partially_paid')
                ->where('invoices.0.can_void', false)
                ->has('payments', 1)
                ->where('payments.0.note', 'Cash')
                ->where('payments.0.can_reverse', true)
                ->where('payments.0.recorded_by', $landlord->owner->name)
                ->has('templates', 1)
                ->where('templates.0.amount_input', '5000.00')
                ->where('today', '2027-01-15')
                ->where('can.manage_charges', true)
                ->where('can.record_payment', true)
                ->where('can.view_payments', true));
    }

    public function test_manager_view_follows_permissions_and_scope(): void
    {
        $landlord = $this->createLandlord();
        $propertyA = Property::factory()->for($landlord)->create();
        $leaseA = Lease::factory()->for(Unit::factory()->for($propertyA))->create();
        $leaseB = Lease::factory()->for(Unit::factory()->for(Property::factory()->for($landlord)))->create();
        $viewer = $this->createManager($landlord, ManagerScope::Selected, [LandlordPermission::TenantsView], [$propertyA])->manager;
        $blind = $this->createManager($landlord, ManagerScope::All, [LandlordPermission::PaymentsView])->manager;

        $this->actingAs($viewer)->get(route('leases.show', $leaseA))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('payments', null)
                ->where('account', null)
                ->where('can.view_payments', false)
                ->where('can.record_payment', false)
                ->where('can.manage_charges', false));
        $this->actingAs($viewer)->get(route('leases.show', $leaseB))->assertForbidden();
        $this->actingAs($blind)->get(route('leases.show', $leaseA))->assertForbidden();
        $this->actingAs($this->createLandlord()->owner)->get(route('leases.show', $leaseA))->assertForbidden();
    }

    public function test_property_page_links_occupied_units_to_their_lease(): void
    {
        $landlord = $this->createLandlord();
        $property = Property::factory()->for($landlord)->create();
        $lease = Lease::factory()->for(Unit::factory()->for($property))->create();
        $noTenants = $this->createManager($landlord, ManagerScope::All, [])->manager;

        $this->actingAs($landlord->owner)->get(route('properties.show', $property))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('units.0.lease_id', $lease->id));
        $this->actingAs($noTenants)->get(route('properties.show', $property))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('units.0.lease_id', null));
    }
}
```

In `tests/Feature/RouteInventoryTest.php` add to `$expected` in `test_phase_3a_routes_exist_with_their_guards`:

```php
            'leases.show' => $landlordStack,
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test --env=testing tests/Feature/Payments/LeaseAccountPageTest.php tests/Feature/RouteInventoryTest.php`
Expected: FAIL (route `leases.show` not defined).

- [ ] **Step 3: Backend**

`app/Modules/Payments/Presenters/AccountRows.php`:

```php
<?php

namespace App\Modules\Payments\Presenters;

use App\Modules\Billing\Enums\InvoiceStatus;
use App\Modules\Billing\Models\ChargeTemplate;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\InvoiceLine;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Support\Money;

/**
 * Array shapes for invoices, payments and dues shared by the landlord and tenant pages.
 */
final class AccountRows
{
    /**
     * @return array<string, mixed>
     */
    public static function invoice(Invoice $invoice, bool $canManage): array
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
            ])->values()->all(),
            'can_void' => $canManage && ! $void && $invoice->paid_amount->isZero(),
        ];
    }

    /**
     * @param  bool  $internal  Landlord-side view: includes the note, proof flag, recorder and reversal reason.
     * @return array<string, mixed>
     */
    public static function payment(Payment $payment, bool $internal, bool $canReverse): array
    {
        return [
            'id' => $payment->id,
            'paid_on' => $payment->paid_on->toDateString(),
            'amount' => $payment->amount,
            'method_label' => $payment->method->label(),
            'status' => $payment->status->value,
            'status_label' => $payment->status->label(),
            'note' => $internal ? $payment->note : null,
            'has_proof' => $internal && $payment->proof_path !== null,
            'recorded_by' => $internal ? $payment->recordedBy?->name : null,
            'reversal_reason' => $internal ? $payment->reversal_reason : null,
            'can_reverse' => $canReverse && $payment->status === PaymentStatus::Succeeded,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function template(ChargeTemplate $template): array
    {
        return [
            'id' => $template->id,
            'name' => $template->name,
            'amount' => $template->amount,
            'amount_input' => $template->amount->toDecimalString(),
            'active' => $template->active,
        ];
    }
}
```

`app/Modules/Payments/Http/Controllers/LeaseAccountController.php`:

```php
<?php

namespace App\Modules\Payments\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Billing\Models\ChargeTemplate;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Presenters\AccountRows;
use App\Modules\Payments\Queries\LeaseAccountSummary;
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

        $lease->load(['tenant', 'unit.property']);
        $canManageCharges = Gate::allows('create', [ChargeTemplate::class, $lease]);
        $canRecord = Gate::allows('create', [Payment::class, $lease]);
        $canViewPayments = Gate::allows('viewAny', Payment::class);

        return Inertia::render('leases/show', [
            'lease' => [
                'id' => $lease->id,
                'tenant' => ['id' => $lease->tenant->id, 'name' => $lease->tenant->name, 'phone' => $lease->tenant->phone],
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
                'status_label' => $lease->status->label(),
            ],
            'account' => $canViewPayments ? $summary->for($lease) : null,
            'invoices' => Invoice::query()
                ->where('lease_id', $lease->id)
                ->with('lines')
                ->orderByDesc('due_on')
                ->orderByDesc('id')
                ->get()
                ->map(fn (Invoice $invoice) => AccountRows::invoice($invoice, $canManageCharges))
                ->all(),
            'payments' => $canViewPayments
                ? Payment::query()
                    ->where('lease_id', $lease->id)
                    ->with('recordedBy')
                    ->orderByDesc('paid_on')
                    ->orderByDesc('id')
                    ->get()
                    ->map(fn (Payment $payment) => AccountRows::payment($payment, internal: true, canReverse: $canRecord))
                    ->all()
                : null,
            'templates' => ChargeTemplate::query()
                ->where('lease_id', $lease->id)
                ->orderBy('id')
                ->get()
                ->map(fn (ChargeTemplate $template) => AccountRows::template($template))
                ->all(),
            'today' => BusinessDate::today()->toDateString(),
            'can' => [
                'manage_charges' => $canManageCharges,
                'record_payment' => $canRecord,
                'view_payments' => $canViewPayments,
            ],
        ]);
    }
}
```

Replace `app/Modules/Payments/routes.php`:

```php
<?php

use App\Modules\Payments\Http\Controllers\LeaseAccountController;
use App\Modules\Payments\Http\Controllers\PaymentController;
use Illuminate\Support\Facades\Route;

// Landlord-context routes. The provider wraps this file in the landlord middleware stack.
Route::get('leases/{lease}', [LeaseAccountController::class, 'show'])
    ->whereNumber('lease')
    ->name('leases.show');
Route::post('leases/{lease}/payments', [PaymentController::class, 'store'])
    ->whereNumber('lease')
    ->middleware('throttle:30,1')
    ->name('payments.store');
Route::post('payments/{payment}/reverse', [PaymentController::class, 'reverse'])
    ->whereNumber('payment')
    ->name('payments.reverse');
Route::get('payments/{payment}/proof', [PaymentController::class, 'proof'])
    ->whereNumber('payment')
    ->name('payments.proof');
```

In `app/Modules/Portfolio/Contracts/UnitOccupancy.php` add:

```php
    /**
     * Active lease id for each occupied unit among $unitIds.
     *
     * @param  array<int, int>  $unitIds
     * @return array<int, int> unit id => lease id
     */
    public function activeLeaseIds(array $unitIds): array;
```

In `app/Modules/Tenancy/Queries/LeaseUnitOccupancy.php` add:

```php
    public function activeLeaseIds(array $unitIds): array
    {
        if ($unitIds === []) {
            return [];
        }

        $ids = [];

        Lease::query()
            ->whereIn('unit_id', array_values($unitIds))
            ->where('status', LeaseStatus::Active->value)
            ->get(['id', 'unit_id'])
            ->each(function (Lease $lease) use (&$ids): void {
                $ids[$lease->unit_id] = $lease->id;
            });

        return $ids;
    }
```

In `app/Modules/Portfolio/Http/Controllers/PropertyController.php` `show()`:

```php
        $unitIds = $units->map(fn (Unit $unit) => $unit->id)->all();
        $occupants = $this->occupancy->occupants($unitIds);
        $leaseIds = $this->occupancy->activeLeaseIds($unitIds);
        $seesTenants = $scope->grants(LandlordPermission::TenantsView);
        $canManage = $scope->canManageProperty($property->landlord_id, $property->id);

        return Inertia::render('properties/show', [
            'property' => $this->detail($property),
            'units' => $units->map(fn (Unit $unit) => [
                'id' => $unit->id,
                'label' => $unit->label,
                'occupied' => array_key_exists($unit->id, $occupants),
                'tenant_name' => $seesTenants ? ($occupants[$unit->id] ?? null) : null,
                'lease_id' => $seesTenants ? ($leaseIds[$unit->id] ?? null) : null,
            ]),
```

(keep the rest of `show()` unchanged).

- [ ] **Step 4: Run backend tests**

Run: `php artisan test --env=testing tests/Feature/Payments/LeaseAccountPageTest.php`
Expected: FAIL only with `Inertia page component file [leases/show] does not exist` (pages are checked). Continue.

- [ ] **Step 5: Types and helpers**

`resources/js/types/billing.ts`:

```ts
import type { Money } from './portfolio';

export type InvoiceStatus = 'open' | 'partially_paid' | 'paid' | 'void';

export type InvoiceLineRow = {
    id: number;
    type: 'rent' | 'dues' | 'late_fee' | 'one_off';
    type_label: string;
    name: string;
    amount: Money;
    paid_amount: Money;
};

export type InvoiceRow = {
    id: number;
    kind: 'period' | 'one_off';
    period_start: string | null;
    period_end: string | null;
    due_on: string;
    status: InvoiceStatus;
    status_label: string;
    total: Money;
    paid_amount: Money;
    outstanding: Money;
    lines: InvoiceLineRow[];
    can_void: boolean;
};

export type PaymentStatus = 'succeeded' | 'reversed';

export type PaymentRow = {
    id: number;
    paid_on: string;
    amount: Money;
    method_label: string;
    status: PaymentStatus;
    status_label: string;
    note: string | null;
    has_proof: boolean;
    recorded_by: string | null;
    reversal_reason: string | null;
    can_reverse: boolean;
};

export type ChargeTemplateRow = {
    id: number;
    name: string;
    amount: Money;
    amount_input: string;
    active: boolean;
};

export type LeaseAccount = {
    balance: Money;
    outstanding: Money;
    credit: Money;
};

export type LeaseDetail = {
    id: number;
    tenant: { id: number; name: string; phone: string };
    unit_label: string;
    property_name: string;
    starts_on: string;
    ends_on: string;
    terminated_on: string | null;
    cancelled: boolean;
    billing_starts_on: string;
    period_label: string;
    rent: Money;
    status: 'upcoming' | 'active' | 'ended';
    status_label: string;
};
```

Append to `resources/js/types/index.ts`:

```ts
export type * from './billing';
```

In `resources/js/types/portfolio.ts` add `lease_id: number | null;` to `UnitRow`.

`resources/js/lib/billing.ts`:

```ts
import type { InvoiceStatus, PaymentStatus } from '@/types';

type BadgeVariant = 'default' | 'secondary' | 'destructive' | 'outline';

export const invoiceStatusVariant: Record<InvoiceStatus, BadgeVariant> = {
    open: 'secondary',
    partially_paid: 'secondary',
    paid: 'default',
    void: 'outline',
};

export const paymentStatusVariant: Record<PaymentStatus, BadgeVariant> = {
    succeeded: 'default',
    reversed: 'outline',
};
```

- [ ] **Step 6: Components**

`resources/js/components/billing/account-summary.tsx`:

```tsx
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { formatMoney } from '@/lib/money';
import type { LeaseAccount } from '@/types';

type Props = {
    account: LeaseAccount;
    /** Wording for the reader: the landlord side or the tenant. */
    viewer?: 'landlord' | 'tenant';
};

export default function AccountSummary({
    account,
    viewer = 'landlord',
}: Props) {
    const balance = account.balance.amount;
    const tenant = viewer === 'tenant';
    const caption =
        balance > 0
            ? tenant
                ? 'You owe'
                : 'Owed by the tenant'
            : balance < 0
              ? tenant
                  ? 'You are in credit'
                  : 'Tenant is in credit'
              : 'All settled';

    return (
        <div className="grid gap-4 sm:grid-cols-3">
            <Card>
                <CardHeader className="pb-2">
                    <CardTitle className="text-sm font-medium text-muted-foreground">
                        Balance
                    </CardTitle>
                </CardHeader>
                <CardContent>
                    <p
                        className="text-2xl font-semibold"
                        data-test="account-balance"
                    >
                        {formatMoney({
                            ...account.balance,
                            amount: Math.abs(balance),
                        })}
                    </p>
                    <p className="text-sm text-muted-foreground">{caption}</p>
                </CardContent>
            </Card>
            <Card>
                <CardHeader className="pb-2">
                    <CardTitle className="text-sm font-medium text-muted-foreground">
                        Unpaid invoices
                    </CardTitle>
                </CardHeader>
                <CardContent>
                    <p className="text-2xl font-semibold">
                        {formatMoney(account.outstanding)}
                    </p>
                </CardContent>
            </Card>
            <Card>
                <CardHeader className="pb-2">
                    <CardTitle className="text-sm font-medium text-muted-foreground">
                        Unused credit
                    </CardTitle>
                </CardHeader>
                <CardContent>
                    <p className="text-2xl font-semibold">
                        {formatMoney(account.credit)}
                    </p>
                    <p className="text-sm text-muted-foreground">
                        Applied to the next invoice
                    </p>
                </CardContent>
            </Card>
        </div>
    );
}
```

`resources/js/components/billing/invoice-list.tsx`:

```tsx
import type { ReactNode } from 'react';
import { Badge } from '@/components/ui/badge';
import { invoiceStatusVariant } from '@/lib/billing';
import { formatMoney } from '@/lib/money';
import type { InvoiceRow } from '@/types';

type Props = {
    invoices: InvoiceRow[];
    renderActions?: (invoice: InvoiceRow) => ReactNode;
};

export default function InvoiceList({ invoices, renderActions }: Props) {
    if (invoices.length === 0) {
        return <p className="text-sm text-muted-foreground">No invoices yet.</p>;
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
                                <ul className="text-muted-foreground">
                                    {invoice.lines.map((line) => (
                                        <li key={line.id}>
                                            {line.name}:{' '}
                                            {formatMoney(line.amount)}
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

`resources/js/components/billing/payment-list.tsx`:

```tsx
import type { ReactNode } from 'react';
import { Badge } from '@/components/ui/badge';
import { paymentStatusVariant } from '@/lib/billing';
import { formatMoney } from '@/lib/money';
import type { PaymentRow } from '@/types';

type Props = {
    payments: PaymentRow[];
    renderActions?: (payment: PaymentRow) => ReactNode;
};

export default function PaymentList({ payments, renderActions }: Props) {
    if (payments.length === 0) {
        return <p className="text-sm text-muted-foreground">No payments yet.</p>;
    }

    return (
        <div className="overflow-x-auto">
            <table className="w-full text-left text-sm">
                <thead className="border-b text-muted-foreground">
                    <tr>
                        <th className="py-2 font-medium">Paid on</th>
                        <th className="py-2 text-right font-medium">Amount</th>
                        <th className="py-2 font-medium">Status</th>
                        <th className="py-2 font-medium">Details</th>
                        {renderActions && <th className="py-2 font-medium" />}
                    </tr>
                </thead>
                <tbody>
                    {payments.map((payment) => (
                        <tr
                            key={payment.id}
                            className="border-b align-top"
                            data-test={`payment-${payment.id}`}
                        >
                            <td className="py-2">{payment.paid_on}</td>
                            <td className="py-2 text-right">
                                {formatMoney(payment.amount)}
                            </td>
                            <td className="py-2">
                                <Badge
                                    variant={
                                        paymentStatusVariant[payment.status]
                                    }
                                >
                                    {payment.status_label}
                                </Badge>
                            </td>
                            <td className="py-2 text-muted-foreground">
                                <div>{payment.method_label}</div>
                                {payment.note && <div>{payment.note}</div>}
                                {payment.recorded_by && (
                                    <div>By {payment.recorded_by}</div>
                                )}
                                {payment.reversal_reason && (
                                    <div>Reversed: {payment.reversal_reason}</div>
                                )}
                            </td>
                            {renderActions && (
                                <td className="py-2 text-right">
                                    {renderActions(payment)}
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

`resources/js/components/billing/record-payment-dialog.tsx`:

```tsx
import { Form } from '@inertiajs/react';
import { useState } from 'react';
import InputError from '@/components/input-error';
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
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { store } from '@/routes/payments';

type Props = { leaseId: number; today: string };

export default function RecordPaymentDialog({ leaseId, today }: Props) {
    const [open, setOpen] = useState(false);
    // One key per dialog opening: a double submit or retry is recognised server-side as the same write.
    const [idempotencyKey, setIdempotencyKey] = useState(() =>
        crypto.randomUUID(),
    );
    const onOpenChange = (next: boolean) => {
        if (next) {
            setIdempotencyKey(crypto.randomUUID());
        }

        setOpen(next);
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogTrigger asChild>
                <Button type="button" data-test="record-payment">
                    Record payment
                </Button>
            </DialogTrigger>
            <DialogContent>
                <DialogTitle>Record a payment</DialogTitle>
                <DialogDescription>
                    Money the tenant paid you directly, by cash or transfer. It
                    pays the oldest unpaid invoice first; any extra is kept as
                    credit.
                </DialogDescription>
                <Form
                    {...store.form(leaseId)}
                    options={{ preserveScroll: true }}
                    resetOnSuccess
                    onSuccess={() => setOpen(false)}
                    className="space-y-4"
                >
                    {({ processing, errors }) => (
                        <>
                            <input
                                type="hidden"
                                name="idempotency_key"
                                value={idempotencyKey}
                            />
                            <div className="grid gap-2">
                                <Label htmlFor="payment-amount">
                                    Amount (₦)
                                </Label>
                                <Input
                                    id="payment-amount"
                                    name="amount"
                                    inputMode="decimal"
                                    placeholder="250,000"
                                    required
                                />
                                <InputError message={errors.amount} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="payment-paid-on">Paid on</Label>
                                <Input
                                    id="payment-paid-on"
                                    name="paid_on"
                                    type="date"
                                    defaultValue={today}
                                    max={today}
                                    required
                                />
                                <InputError message={errors.paid_on} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="payment-note">
                                    Note (optional)
                                </Label>
                                <Input
                                    id="payment-note"
                                    name="note"
                                    maxLength={500}
                                    placeholder="Transfer from GTBank"
                                />
                                <InputError message={errors.note} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="payment-proof">
                                    Proof (optional, JPG, PNG or PDF up to 5
                                    MB)
                                </Label>
                                <Input
                                    id="payment-proof"
                                    name="proof"
                                    type="file"
                                    accept=".jpg,.jpeg,.png,.pdf"
                                />
                                <InputError message={errors.proof} />
                            </div>
                            <DialogFooter className="gap-2">
                                <DialogClose asChild>
                                    <Button type="button" variant="secondary">
                                        Cancel
                                    </Button>
                                </DialogClose>
                                <Button disabled={processing}>
                                    Save payment
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}
```

`resources/js/components/billing/one-off-charge-dialog.tsx`:

```tsx
import { Form } from '@inertiajs/react';
import { useState } from 'react';
import InputError from '@/components/input-error';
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
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { store } from '@/routes/invoices';

type Props = { leaseId: number; today: string };

export default function OneOffChargeDialog({ leaseId, today }: Props) {
    const [open, setOpen] = useState(false);
    // One key per dialog opening: a double submit or retry is recognised server-side as the same write.
    const [idempotencyKey, setIdempotencyKey] = useState(() =>
        crypto.randomUUID(),
    );
    const onOpenChange = (next: boolean) => {
        if (next) {
            setIdempotencyKey(crypto.randomUUID());
        }

        setOpen(next);
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogTrigger asChild>
                <Button type="button" variant="outline" data-test="add-charge">
                    Add charge
                </Button>
            </DialogTrigger>
            <DialogContent>
                <DialogTitle>Add a one-off charge</DialogTitle>
                <DialogDescription>
                    Creates a separate invoice, for example a repair or a
                    replacement key.
                </DialogDescription>
                <Form
                    {...store.form(leaseId)}
                    options={{ preserveScroll: true }}
                    resetOnSuccess
                    onSuccess={() => setOpen(false)}
                    className="space-y-4"
                >
                    {({ processing, errors }) => (
                        <>
                            <input
                                type="hidden"
                                name="idempotency_key"
                                value={idempotencyKey}
                            />
                            <div className="grid gap-2">
                                <Label htmlFor="charge-name">What for</Label>
                                <Input
                                    id="charge-name"
                                    name="name"
                                    maxLength={100}
                                    placeholder="Broken window"
                                    required
                                />
                                <InputError message={errors.name} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="charge-amount">
                                    Amount (₦)
                                </Label>
                                <Input
                                    id="charge-amount"
                                    name="amount"
                                    inputMode="decimal"
                                    placeholder="25,000"
                                    required
                                />
                                <InputError message={errors.amount} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="charge-due-on">Due on</Label>
                                <Input
                                    id="charge-due-on"
                                    name="due_on"
                                    type="date"
                                    defaultValue={today}
                                    required
                                />
                                <InputError message={errors.due_on} />
                            </div>
                            <DialogFooter className="gap-2">
                                <DialogClose asChild>
                                    <Button type="button" variant="secondary">
                                        Cancel
                                    </Button>
                                </DialogClose>
                                <Button disabled={processing}>Add charge</Button>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}
```

`resources/js/components/billing/charge-templates.tsx`:

```tsx
import { Form } from '@inertiajs/react';
import { useState } from 'react';
import ConfirmAction from '@/components/confirm-action';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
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
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatMoney } from '@/lib/money';
import { destroy, store, update } from '@/routes/charge-templates';
import type { ChargeTemplateRow } from '@/types';

function EditTemplateDialog({ template }: { template: ChargeTemplateRow }) {
    const [open, setOpen] = useState(false);
    const [active, setActive] = useState(template.active);

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button type="button" variant="outline" size="sm">
                    Edit
                </Button>
            </DialogTrigger>
            <DialogContent>
                <DialogTitle>Edit {template.name}</DialogTitle>
                <DialogDescription>
                    Changes apply to rent invoices issued from now on.
                </DialogDescription>
                <Form
                    {...update.form(template.id)}
                    options={{ preserveScroll: true }}
                    onSuccess={() => setOpen(false)}
                    className="space-y-4"
                >
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor={`template-name-${template.id}`}>
                                    Name
                                </Label>
                                <Input
                                    id={`template-name-${template.id}`}
                                    name="name"
                                    defaultValue={template.name}
                                    maxLength={100}
                                    required
                                />
                                <InputError message={errors.name} />
                            </div>
                            <div className="grid gap-2">
                                <Label
                                    htmlFor={`template-amount-${template.id}`}
                                >
                                    Amount per period (₦)
                                </Label>
                                <Input
                                    id={`template-amount-${template.id}`}
                                    name="amount"
                                    inputMode="decimal"
                                    defaultValue={template.amount_input}
                                    required
                                />
                                <InputError message={errors.amount} />
                            </div>
                            <label className="flex items-center gap-2 text-sm">
                                <input
                                    type="hidden"
                                    name="active"
                                    value={active ? '1' : '0'}
                                />
                                <input
                                    type="checkbox"
                                    checked={active}
                                    onChange={(event) =>
                                        setActive(event.target.checked)
                                    }
                                />
                                Add to new rent invoices
                            </label>
                            <DialogFooter className="gap-2">
                                <DialogClose asChild>
                                    <Button type="button" variant="secondary">
                                        Cancel
                                    </Button>
                                </DialogClose>
                                <Button disabled={processing}>Save</Button>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}

type Props = {
    leaseId: number;
    templates: ChargeTemplateRow[];
    canManage: boolean;
};

export default function ChargeTemplates({
    leaseId,
    templates,
    canManage,
}: Props) {
    return (
        <section className="space-y-4">
            <div>
                <h2 className="text-lg font-semibold">Dues</h2>
                <p className="text-sm text-muted-foreground">
                    Added to every rent invoice issued from now on, once per
                    rent period. Invoices already issued do not change.
                </p>
            </div>
            {templates.length === 0 ? (
                <p className="text-sm text-muted-foreground">No dues.</p>
            ) : (
                <ul className="divide-y rounded-md border">
                    {templates.map((template) => (
                        <li
                            key={template.id}
                            className="flex flex-wrap items-center justify-between gap-2 p-3 text-sm"
                        >
                            <div className="flex items-center gap-2">
                                <span className="font-medium">
                                    {template.name}
                                </span>
                                <span>{formatMoney(template.amount)}</span>
                                {!template.active && (
                                    <Badge variant="outline">Paused</Badge>
                                )}
                            </div>
                            {canManage && (
                                <div className="flex gap-2">
                                    <EditTemplateDialog template={template} />
                                    <ConfirmAction
                                        form={destroy.form(template.id)}
                                        triggerLabel="Remove"
                                        triggerSize="sm"
                                        variant="outline"
                                        title={`Remove ${template.name}?`}
                                        description="New rent invoices will not include it. Invoices already issued keep it."
                                        confirmLabel="Remove"
                                        testId={`remove-template-${template.id}`}
                                    />
                                </div>
                            )}
                        </li>
                    ))}
                </ul>
            )}
            {canManage && (
                <Form
                    {...store.form(leaseId)}
                    options={{ preserveScroll: true }}
                    resetOnSuccess
                    className="flex flex-wrap items-end gap-2"
                >
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-1">
                                <Label htmlFor="new-template-name">Name</Label>
                                <Input
                                    id="new-template-name"
                                    name="name"
                                    maxLength={100}
                                    placeholder="Service charge"
                                    required
                                />
                                <InputError message={errors.name} />
                            </div>
                            <div className="grid gap-1">
                                <Label htmlFor="new-template-amount">
                                    Amount per period (₦)
                                </Label>
                                <Input
                                    id="new-template-amount"
                                    name="amount"
                                    inputMode="decimal"
                                    placeholder="50,000"
                                    required
                                />
                                <InputError message={errors.amount} />
                            </div>
                            <Button variant="outline" disabled={processing}>
                                Add dues
                            </Button>
                        </>
                    )}
                </Form>
            )}
        </section>
    );
}
```

- [ ] **Step 7: Page and links**

`resources/js/pages/leases/show.tsx`:

```tsx
import { Head, Link, usePage } from '@inertiajs/react';
import AccountSummary from '@/components/billing/account-summary';
import ChargeTemplates from '@/components/billing/charge-templates';
import InvoiceList from '@/components/billing/invoice-list';
import OneOffChargeDialog from '@/components/billing/one-off-charge-dialog';
import PaymentList from '@/components/billing/payment-list';
import RecordPaymentDialog from '@/components/billing/record-payment-dialog';
import ConfirmAction from '@/components/confirm-action';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatMoney } from '@/lib/money';
import { markVoid } from '@/routes/invoices';
import { proof, reverse } from '@/routes/payments';
import { index as tenantsIndex, show as tenantShow } from '@/routes/tenants';
import type {
    ChargeTemplateRow,
    InvoiceRow,
    LeaseAccount,
    LeaseDetail,
    PaymentRow,
} from '@/types';

type Props = {
    lease: LeaseDetail;
    account: LeaseAccount | null;
    invoices: InvoiceRow[];
    payments: PaymentRow[] | null;
    templates: ChargeTemplateRow[];
    today: string;
    can: {
        manage_charges: boolean;
        record_payment: boolean;
        view_payments: boolean;
    };
};

export default function LeasesShow({
    lease,
    account,
    invoices,
    payments,
    templates,
    today,
    can,
}: Props) {
    const { errors } = usePage().props;
    const title = `${lease.property_name} · ${lease.unit_label}`;

    return (
        <>
            <Head title={title} />
            <div className="space-y-8 p-4">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div className="space-y-2">
                        <Heading
                            title={title}
                            description={`${lease.starts_on} to ${lease.ends_on} · ${formatMoney(lease.rent)} ${lease.period_label.toLowerCase()}`}
                        />
                        <div className="flex items-center gap-2 text-sm">
                            <Badge variant="outline">{lease.status_label}</Badge>
                            <Link
                                href={tenantShow(lease.tenant.id)}
                                className="hover:underline"
                            >
                                {lease.tenant.name}
                            </Link>
                        </div>
                        {lease.cancelled ? (
                            <p className="text-sm text-muted-foreground">
                                Cancelled.
                            </p>
                        ) : (
                            lease.terminated_on && (
                                <p className="text-sm text-muted-foreground">
                                    Last day {lease.terminated_on}.
                                </p>
                            )
                        )}
                        {lease.billing_starts_on !== lease.starts_on && (
                            <p className="text-sm text-muted-foreground">
                                Billing starts with the period from{' '}
                                {lease.billing_starts_on}.
                            </p>
                        )}
                    </div>
                    <div className="flex gap-2">
                        {can.manage_charges && (
                            <OneOffChargeDialog
                                leaseId={lease.id}
                                today={today}
                            />
                        )}
                        {can.record_payment && (
                            <RecordPaymentDialog
                                leaseId={lease.id}
                                today={today}
                            />
                        )}
                    </div>
                </div>

                {account && <AccountSummary account={account} />}

                <section className="space-y-4">
                    <h2 className="text-lg font-semibold">Invoices</h2>
                    <InputError message={errors.invoice} />
                    <InvoiceList
                        invoices={invoices}
                        renderActions={(invoice) =>
                            invoice.can_void ? (
                                <ConfirmAction
                                    form={markVoid.form(invoice.id)}
                                    triggerLabel="Void"
                                    triggerSize="sm"
                                    variant="outline"
                                    title="Void this invoice?"
                                    description={`Cancels the ${formatMoney(invoice.total)} invoice due ${invoice.due_on}. This cannot be undone and the period is not billed again.`}
                                    confirmLabel="Void invoice"
                                    testId={`void-invoice-${invoice.id}`}
                                />
                            ) : null
                        }
                    />
                </section>

                {payments !== null && (
                    <section className="space-y-4">
                        <h2 className="text-lg font-semibold">Payments</h2>
                        <InputError message={errors.reason ?? errors.payment} />
                        <PaymentList
                            payments={payments}
                            renderActions={(payment) => (
                                <div className="flex justify-end gap-2">
                                    {payment.has_proof && (
                                        <Button variant="link" size="sm" asChild>
                                            <a href={proof.url(payment.id)}>
                                                Proof
                                            </a>
                                        </Button>
                                    )}
                                    {payment.can_reverse && (
                                        <ConfirmAction
                                            form={reverse.form(payment.id)}
                                            triggerLabel="Reverse"
                                            triggerSize="sm"
                                            variant="outline"
                                            title="Reverse this payment?"
                                            description={`Removes the ${formatMoney(payment.amount)} payment of ${payment.paid_on} from this lease. Use this for mistakes or bounced transfers.`}
                                            confirmLabel="Reverse payment"
                                            testId={`reverse-payment-${payment.id}`}
                                        >
                                            <div className="grid gap-2 py-2">
                                                <Label
                                                    htmlFor={`reason-${payment.id}`}
                                                >
                                                    Reason
                                                </Label>
                                                <Input
                                                    id={`reason-${payment.id}`}
                                                    name="reason"
                                                    maxLength={500}
                                                    required
                                                />
                                            </div>
                                        </ConfirmAction>
                                    )}
                                </div>
                            )}
                        />
                    </section>
                )}

                <ChargeTemplates
                    leaseId={lease.id}
                    templates={templates}
                    canManage={can.manage_charges}
                />
            </div>
        </>
    );
}

LeasesShow.layout = {
    breadcrumbs: [{ title: 'Tenants', href: tenantsIndex() }],
};
```

In `resources/js/pages/tenants/show.tsx` change the leases import to `import { create as createLease, end, show as showLease } from '@/routes/leases';` and render the unit label as a link:

```tsx
                                            <Link
                                                href={showLease(lease.id)}
                                                className="font-medium hover:underline"
                                            >
                                                {lease.unit_label}
                                            </Link>
```

(replacing `<div className="font-medium">{lease.unit_label}</div>`).

In `resources/js/pages/properties/show.tsx` change the leases import to `import { create as createLease, show as showLease } from '@/routes/leases';` and replace the occupied badge:

```tsx
                                            {unit.occupied ? (
                                                unit.lease_id ? (
                                                    <Link
                                                        href={showLease(
                                                            unit.lease_id,
                                                        )}
                                                    >
                                                        <Badge>
                                                            {unit.tenant_name ??
                                                                'Occupied'}
                                                        </Badge>
                                                    </Link>
                                                ) : (
                                                    <Badge>
                                                        {unit.tenant_name ??
                                                            'Occupied'}
                                                    </Badge>
                                                )
                                            ) : can.create_lease ? (
```

(the rest of that ternary stays as is).

- [ ] **Step 8: Wayfinder, frontend checks, tests**

```bash
php artisan wayfinder:generate --with-form
npx tsc --noEmit
npx vp check resources/js/types/billing.ts resources/js/types/index.ts resources/js/types/portfolio.ts resources/js/lib/billing.ts resources/js/components/billing resources/js/pages/leases/show.tsx resources/js/pages/tenants/show.tsx resources/js/pages/properties/show.tsx
php artisan test --env=testing tests/Feature/Payments tests/Feature/Portfolio tests/Feature/Tenancy tests/Feature/RouteInventoryTest.php
```

Expected: no type or lint errors; tests PASS.

- [ ] **Step 9: Full suite, lint, analyse, commit**

```bash
php artisan test --env=testing
vendor/bin/pint --dirty
vendor/bin/phpstan analyse --memory-limit=1G
git add app/Modules resources/js tests/Feature
git commit -m "feat(ui): lease account page with invoices, payments, dues and actions"
```

---

### Task 11: Payments list, filters, CSV export, sidebar

**Files:**
- Create: `app/Modules/Payments/Queries/PaymentFilters.php`, `app/Modules/Payments/Support/CsvCell.php`, `app/Modules/Payments/Http/Controllers/PaymentListController.php`, `resources/js/pages/payments/index.tsx`, `tests/Feature/Payments/PaymentListTest.php`
- Modify: `app/Modules/Payments/routes.php`, `resources/js/types/billing.ts`, `resources/js/components/app-sidebar.tsx`, `tests/Feature/RouteInventoryTest.php`
- Test: `tests/Feature/Payments/PaymentListTest.php`

**Interfaces:**
- Consumes: `Payment::visibleTo()`, `PaymentPolicy::viewAny`, `AccountRows::payment()`, `Property::visibleTo()`, `PaymentStatus::options()`, `LandlordAccess::forUserOrFail()`.
- Produces:
  - `PaymentFilters::fromRequest(Request): PaymentFilters` (invalid values ignored), `apply(Builder<Payment>): Builder<Payment>`, `toArray(): array{property_id: int|null, from: string|null, to: string|null, status: string|null}`
  - `CsvCell::text(string): string` (prefixes `'` to cells starting with `= + - @ \t \r`)
  - `GET payments` `payments.index` rendering `payments/index` with `payments` (paginator, 25 per page, rows = `PaymentRow` + `tenant_name`, `property_name`, `unit_label`, `lease_id`), `filters`, `properties: SelectOption[]`, `statuses: Option[]`
  - `GET payments/export` `payments.csv` (streamed CSV, same filters and scope; `Net amount` column is 0.00 for reversed payments)
  - TS types `PaymentListRow`, `Paginated<T>`; sidebar item "Payments" for owners and managers with `tenants.view` + `payments.view`

- [ ] **Step 1: Write the failing tests**

Create `tests/Feature/Payments/PaymentListTest.php`:

```php
<?php

namespace Tests\Feature\Payments;

use App\Modules\Payments\Actions\RecordOfflinePayment;
use App\Modules\Payments\Actions\ReversePayment;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\ManagerScope;
use App\Modules\Portfolio\Models\Landlord;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\CreatesLandlords;
use Tests\Concerns\CreatesManagers;
use Tests\TestCase;

class PaymentListTest extends TestCase
{
    use CreatesLandlords, CreatesManagers, RefreshDatabase;

    private Landlord $landlord;

    private Property $propertyA;

    private Property $propertyB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-15 10:00:00', 'Africa/Lagos'));

        $this->landlord = $this->createLandlord();
        $this->propertyA = Property::factory()->for($this->landlord)->create(['name' => 'Alpha Court']);
        $this->propertyB = Property::factory()->for($this->landlord)->create(['name' => 'Beta House']);
        $leaseA = Lease::factory()->for(Unit::factory()->for($this->propertyA))->create();
        $leaseB = Lease::factory()->for(Unit::factory()->for($this->propertyB))->create();
        $owner = $this->landlord->owner;
        $record = app(RecordOfflinePayment::class);

        $record->handle($leaseA, Money::of(1000, 'NGN'), CarbonImmutable::parse('2027-01-05'), null, null, $owner);
        $reversed = $record->handle($leaseA, Money::of(2000, 'NGN'), CarbonImmutable::parse('2027-01-10'), null, null, $owner);
        $record->handle($leaseB, Money::of(3000, 'NGN'), CarbonImmutable::parse('2027-01-12'), '=HYPERLINK("http://x")', null, $owner);
        app(ReversePayment::class)->handle($reversed, 'Duplicate', $owner);

        // Another landlord's payment must never show up.
        $foreign = Lease::factory()->create();
        $record->handle($foreign, Money::of(9999, 'NGN'), CarbonImmutable::parse('2027-01-11'), null, null, $foreign->tenant->landlord->owner);
    }

    public function test_owner_lists_and_filters_payments(): void
    {
        $owner = $this->landlord->owner;

        $this->actingAs($owner)->get(route('payments.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('payments/index')
                ->where('payments.total', 3)
                ->where('payments.data.0.paid_on', '2027-01-12')
                ->where('payments.data.0.property_name', 'Beta House')
                ->has('properties', 2)
                ->has('statuses', 2));

        $this->actingAs($owner)->get(route('payments.index', ['property_id' => $this->propertyA->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('payments.total', 2)
                ->where('filters.property_id', $this->propertyA->id));
        $this->actingAs($owner)->get(route('payments.index', ['from' => '2027-01-08']))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('payments.total', 2));
        $this->actingAs($owner)->get(route('payments.index', ['to' => '2027-01-08']))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('payments.total', 1));
        $this->actingAs($owner)->get(route('payments.index', ['status' => 'reversed']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('payments.total', 1)
                ->where('payments.data.0.reversal_reason', 'Duplicate'));
        $this->actingAs($owner)->get(route('payments.index', ['from' => 'nonsense', 'status' => 'bogus']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('payments.total', 3)
                ->where('filters.from', null)
                ->where('filters.status', null));
    }

    public function test_selected_manager_sees_only_scoped_payments(): void
    {
        $manager = $this->createManager($this->landlord, ManagerScope::Selected, [LandlordPermission::TenantsView, LandlordPermission::PaymentsView], [$this->propertyA])->manager;

        $this->actingAs($manager)->get(route('payments.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('payments.total', 2)->has('properties', 1));
        $this->actingAs($manager)->get(route('payments.index', ['property_id' => $this->propertyB->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('payments.total', 0));

        $csv = $this->actingAs($manager)->get(route('payments.csv'))->assertOk()->streamedContent();
        $this->assertStringContainsString('Alpha Court', $csv);
        $this->assertStringNotContainsString('Beta House', $csv);
    }

    public function test_payments_view_is_required(): void
    {
        $noPayments = $this->createManager($this->landlord, ManagerScope::All, [LandlordPermission::TenantsView])->manager;
        $noTenants = $this->createManager($this->landlord, ManagerScope::All, [LandlordPermission::PaymentsView])->manager;

        foreach ([$noPayments, $noTenants] as $manager) {
            $this->actingAs($manager)->get(route('payments.index'))->assertForbidden();
            $this->actingAs($manager)->get(route('payments.csv'))->assertForbidden();
        }
    }

    public function test_csv_export_respects_filters_and_neutralizes_formulas(): void
    {
        $response = $this->actingAs($this->landlord->owner)->get(route('payments.csv'))->assertOk();

        $this->assertStringContainsString('text/csv', (string) $response->headers->get('Content-Type'));
        $lines = array_values(array_filter(explode("\n", $response->streamedContent())));
        $this->assertCount(4, $lines);
        $this->assertStringStartsWith('"Paid on",Tenant,Property,Unit,Amount,"Net amount",Currency', $lines[0]);
        $this->assertStringContainsString(',30.00,30.00,NGN,', $lines[3]);
        $this->assertStringContainsString(',20.00,0.00,NGN,', $lines[2]);
        $this->assertStringContainsString("'=HYPERLINK", $lines[3]);

        $reversed = $this->actingAs($this->landlord->owner)->get(route('payments.csv', ['status' => 'reversed']))->streamedContent();
        $this->assertCount(2, array_filter(explode("\n", $reversed)));
        $this->assertStringContainsString('Duplicate', $reversed);
    }
}
```

In `tests/Feature/RouteInventoryTest.php` add to `$expected` in `test_phase_3a_routes_exist_with_their_guards`:

```php
            'payments.index' => $landlordStack,
            'payments.csv' => $landlordStack,
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test --env=testing tests/Feature/Payments/PaymentListTest.php`
Expected: FAIL (routes not defined).

- [ ] **Step 3: Backend**

`app/Modules/Payments/Queries/PaymentFilters.php`:

```php
<?php

namespace App\Modules\Payments\Queries;

use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Models\Lease;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Filters for the payments list and its CSV export. Invalid values are ignored rather than rejected.
 */
final readonly class PaymentFilters
{
    public function __construct(
        public ?int $propertyId,
        public ?string $from,
        public ?string $to,
        public ?PaymentStatus $status,
    ) {}

    public static function fromRequest(Request $request): self
    {
        $property = $request->query('property_id');
        $status = $request->query('status');

        return new self(
            is_string($property) && ctype_digit($property) ? (int) $property : null,
            self::date($request->query('from')),
            self::date($request->query('to')),
            is_string($status) ? PaymentStatus::tryFrom($status) : null,
        );
    }

    /**
     * @param  Builder<Payment>  $query
     * @return Builder<Payment>
     */
    public function apply(Builder $query): Builder
    {
        if ($this->propertyId !== null) {
            $query->whereIn('payments.lease_id', Lease::query()
                ->select('leases.id')
                ->whereIn('leases.unit_id', Unit::query()->select('units.id')->where('units.property_id', $this->propertyId)));
        }

        if ($this->from !== null) {
            $query->where('payments.paid_on', '>=', $this->from);
        }

        if ($this->to !== null) {
            $query->where('payments.paid_on', '<=', $this->to);
        }

        if ($this->status !== null) {
            $query->where('payments.status', $this->status->value);
        }

        return $query;
    }

    /**
     * @return array{property_id: int|null, from: string|null, to: string|null, status: string|null}
     */
    public function toArray(): array
    {
        return [
            'property_id' => $this->propertyId,
            'from' => $this->from,
            'to' => $this->to,
            'status' => $this->status?->value,
        ];
    }

    private static function date(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $parsed !== false && $parsed->format('Y-m-d') === $value ? $value : null;
    }
}
```

`app/Modules/Payments/Support/CsvCell.php`:

```php
<?php

namespace App\Modules\Payments\Support;

/**
 * Stops spreadsheet apps from executing user text as a formula (CSV injection).
 */
final class CsvCell
{
    public static function text(string $value): string
    {
        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }
}
```

`app/Modules/Payments/Http/Controllers/PaymentListController.php`:

```php
<?php

namespace App\Modules\Payments\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Presenters\AccountRows;
use App\Modules\Payments\Queries\PaymentFilters;
use App\Modules\Payments\Support\CsvCell;
use App\Modules\Portfolio\Access\AccessScope;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Models\Property;
use App\Support\BusinessDate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PaymentListController extends Controller
{
    public function __construct(private readonly LandlordAccess $access) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Payment::class);

        $scope = $this->scope($request);
        $filters = PaymentFilters::fromRequest($request);

        $payments = $this->query($scope, $filters)
            ->orderByDesc('paid_on')
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (Payment $payment) => [
                ...AccountRows::payment($payment, internal: true, canReverse: false),
                'tenant_name' => $payment->tenant->name,
                'property_name' => $payment->lease->unit->property->name,
                'unit_label' => $payment->lease->unit->label,
                'lease_id' => $payment->lease_id,
            ]);

        return Inertia::render('payments/index', [
            'payments' => $payments,
            'filters' => $filters->toArray(),
            'properties' => Property::query()
                ->visibleTo($scope)
                ->orderBy('name')
                ->get(['properties.id', 'properties.name'])
                ->map(fn (Property $property) => ['id' => $property->id, 'label' => $property->name]),
            'statuses' => PaymentStatus::options(),
        ]);
    }

    public function csv(Request $request): StreamedResponse
    {
        Gate::authorize('viewAny', Payment::class);

        $query = $this->query($this->scope($request), PaymentFilters::fromRequest($request))
            ->orderBy('paid_on')
            ->orderBy('id');

        return response()->streamDownload(function () use ($query): void {
            $out = fopen('php://output', 'w');

            if ($out === false) {
                return;
            }

            fputcsv($out, [
                'Paid on', 'Tenant', 'Property', 'Unit', 'Amount', 'Net amount', 'Currency', 'Status', 'Method',
                'Note', 'Recorded by', 'Reversed at', 'Reversal reason',
            ], ',', '"', '');

            $query->chunk(500, function (Collection $payments) use ($out): void {
                foreach ($payments as $payment) {
                    /** @var Payment $payment */
                    fputcsv($out, [
                        $payment->paid_on->toDateString(),
                        CsvCell::text($payment->tenant->name),
                        CsvCell::text($payment->lease->unit->property->name),
                        CsvCell::text($payment->lease->unit->label),
                        $payment->amount->toDecimalString(),
                        // Reversed payments net to zero, so summing this column gives money actually received.
                        $payment->status === PaymentStatus::Succeeded ? $payment->amount->toDecimalString() : '0.00',
                        $payment->amount->currency,
                        $payment->status->label(),
                        $payment->method->label(),
                        CsvCell::text($payment->note ?? ''),
                        CsvCell::text($payment->recordedBy?->name ?? ''),
                        $payment->reversed_at?->toDateTimeString() ?? '',
                        CsvCell::text($payment->reversal_reason ?? ''),
                    ], ',', '"', '');
                }
            });

            fclose($out);
        }, 'payments-'.BusinessDate::today()->toDateString().'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * @return Builder<Payment>
     */
    private function query(AccessScope $scope, PaymentFilters $filters): Builder
    {
        return $filters->apply(Payment::query()->visibleTo($scope))
            ->with(['tenant', 'lease.unit.property', 'recordedBy']);
    }

    private function scope(Request $request): AccessScope
    {
        /** @var User $user */
        $user = $request->user();

        return $this->access->forUserOrFail($user);
    }
}
```

In `app/Modules/Payments/routes.php` add `use App\Modules\Payments\Http\Controllers\PaymentListController;` and append:

```php
Route::get('payments', [PaymentListController::class, 'index'])->name('payments.index');
// "export" is a JS reserved word, so the route name avoids it for Wayfinder.
Route::get('payments/export', [PaymentListController::class, 'csv'])->name('payments.csv');
```

- [ ] **Step 4: Frontend**

Append to `resources/js/types/billing.ts`:

```ts
export type PaymentListRow = PaymentRow & {
    tenant_name: string;
    property_name: string;
    unit_label: string;
    lease_id: number;
};

export type Paginated<T> = {
    data: T[];
    current_page: number;
    last_page: number;
    total: number;
    prev_page_url: string | null;
    next_page_url: string | null;
};
```

`resources/js/pages/payments/index.tsx`:

```tsx
import { Form, Head, Link } from '@inertiajs/react';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { paymentStatusVariant } from '@/lib/billing';
import { formatMoney } from '@/lib/money';
import { show as showLease } from '@/routes/leases';
import { csv, index } from '@/routes/payments';
import type { Option, Paginated, PaymentListRow, SelectOption } from '@/types';

type Filters = {
    property_id: number | null;
    from: string | null;
    to: string | null;
    status: string | null;
};

type Props = {
    payments: Paginated<PaymentListRow>;
    filters: Filters;
    properties: SelectOption[];
    statuses: Option[];
};

const selectClass = 'h-9 rounded-md border bg-transparent px-3 text-sm';

export default function PaymentsIndex({
    payments,
    filters,
    properties,
    statuses,
}: Props) {
    const query = Object.fromEntries(
        Object.entries(filters).filter(
            ([, value]) => value !== null && value !== '',
        ),
    ) as Record<string, string | number>;

    return (
        <>
            <Head title="Payments" />
            <div className="space-y-6 p-4">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <Heading
                        title="Payments"
                        description={`${payments.total} payment${payments.total === 1 ? '' : 's'}`}
                    />
                    <Button variant="outline" asChild>
                        <a href={csv.url({ query })}>Download CSV</a>
                    </Button>
                </div>

                <Form
                    {...index.form()}
                    className="flex flex-wrap items-end gap-3"
                >
                    <div className="grid gap-1">
                        <Label htmlFor="property_id">Property</Label>
                        <select
                            id="property_id"
                            name="property_id"
                            defaultValue={filters.property_id ?? ''}
                            className={selectClass}
                        >
                            <option value="">All properties</option>
                            {properties.map((property) => (
                                <option key={property.id} value={property.id}>
                                    {property.label}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div className="grid gap-1">
                        <Label htmlFor="from">From</Label>
                        <Input
                            id="from"
                            name="from"
                            type="date"
                            defaultValue={filters.from ?? ''}
                        />
                    </div>
                    <div className="grid gap-1">
                        <Label htmlFor="to">To</Label>
                        <Input
                            id="to"
                            name="to"
                            type="date"
                            defaultValue={filters.to ?? ''}
                        />
                    </div>
                    <div className="grid gap-1">
                        <Label htmlFor="status">Status</Label>
                        <select
                            id="status"
                            name="status"
                            defaultValue={filters.status ?? ''}
                            className={selectClass}
                        >
                            <option value="">Any status</option>
                            {statuses.map((status) => (
                                <option key={status.value} value={status.value}>
                                    {status.label}
                                </option>
                            ))}
                        </select>
                    </div>
                    <Button type="submit" variant="secondary">
                        Filter
                    </Button>
                    <Button variant="link" asChild>
                        <Link href={index()}>Clear</Link>
                    </Button>
                </Form>

                {payments.data.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        No payments match.
                    </p>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-left text-sm">
                            <thead className="border-b text-muted-foreground">
                                <tr>
                                    <th className="py-2 font-medium">Paid on</th>
                                    <th className="py-2 font-medium">Tenant</th>
                                    <th className="py-2 font-medium">Unit</th>
                                    <th className="py-2 text-right font-medium">
                                        Amount
                                    </th>
                                    <th className="py-2 font-medium">Status</th>
                                    <th className="py-2 font-medium">Note</th>
                                </tr>
                            </thead>
                            <tbody>
                                {payments.data.map((payment) => (
                                    <tr key={payment.id} className="border-b">
                                        <td className="py-2">
                                            {payment.paid_on}
                                        </td>
                                        <td className="py-2">
                                            <Link
                                                href={showLease(
                                                    payment.lease_id,
                                                )}
                                                className="hover:underline"
                                            >
                                                {payment.tenant_name}
                                            </Link>
                                        </td>
                                        <td className="py-2">
                                            {payment.property_name} ·{' '}
                                            {payment.unit_label}
                                        </td>
                                        <td className="py-2 text-right">
                                            {formatMoney(payment.amount)}
                                        </td>
                                        <td className="py-2">
                                            <Badge
                                                variant={
                                                    paymentStatusVariant[
                                                        payment.status
                                                    ]
                                                }
                                            >
                                                {payment.status_label}
                                            </Badge>
                                        </td>
                                        <td className="py-2 text-muted-foreground">
                                            {payment.reversal_reason ??
                                                payment.note}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}

                {payments.last_page > 1 && (
                    <div className="flex items-center justify-between text-sm">
                        <span>
                            Page {payments.current_page} of{' '}
                            {payments.last_page}
                        </span>
                        <div className="flex gap-2">
                            {payments.prev_page_url && (
                                <Button variant="outline" size="sm" asChild>
                                    <Link href={payments.prev_page_url}>
                                        Previous
                                    </Link>
                                </Button>
                            )}
                            {payments.next_page_url && (
                                <Button variant="outline" size="sm" asChild>
                                    <Link href={payments.next_page_url}>
                                        Next
                                    </Link>
                                </Button>
                            )}
                        </div>
                    </div>
                )}
            </div>
        </>
    );
}

PaymentsIndex.layout = {
    breadcrumbs: [{ title: 'Payments', href: index() }],
};
```

In `resources/js/components/app-sidebar.tsx`:
- change the icon import to `import { Building2, House, LayoutGrid, UserCog, Users, Wallet } from 'lucide-react';`
- add `import { index as paymentsIndex } from '@/routes/payments';`
- after the Tenants block add:

```tsx
        if (
            isOwner ||
            (permissions.includes('tenants.view') &&
                permissions.includes('payments.view'))
        ) {
            mainNavItems.push({
                title: 'Payments',
                href: paymentsIndex(),
                icon: Wallet,
            });
        }
```

- [ ] **Step 5: Wayfinder, frontend checks, tests**

```bash
php artisan wayfinder:generate --with-form
npx tsc --noEmit
npx vp check resources/js/types/billing.ts resources/js/pages/payments/index.tsx resources/js/components/app-sidebar.tsx
php artisan test --env=testing tests/Feature/Payments tests/Feature/RouteInventoryTest.php
```

Expected: no errors; tests PASS.

- [ ] **Step 6: Full suite, lint, analyse, commit**

```bash
php artisan test --env=testing
vendor/bin/pint --dirty
vendor/bin/phpstan analyse --memory-limit=1G
git add app/Modules/Payments resources/js tests/Feature
git commit -m "feat(payments): filtered payments list, CSV export and sidebar entry"
```

---

### Task 12: Tenant lease page (read-only)

**Files:**
- Create: `app/Modules/Payments/routes-tenant.php`, `app/Modules/Payments/Http/Controllers/TenantLeaseController.php`, `resources/js/pages/tenant/lease.tsx`, `tests/Feature/Payments/TenantLeasePageTest.php`
- Modify: `app/Modules/Payments/PaymentsServiceProvider.php`, `resources/js/pages/tenant/homes.tsx`, `tests/Feature/RouteInventoryTest.php`
- Test: `tests/Feature/Payments/TenantLeasePageTest.php`, `tests/Feature/RouteInventoryTest.php`

**Interfaces:**
- Consumes: `TenancyServiceProvider::TENANT_MIDDLEWARE`, `Tenant::$user_id`, `LeaseAccountSummary`, `AccountRows::invoice|payment`, components `AccountSummary` (with `viewer="tenant"`), `InvoiceList`, `PaymentList`, TS `Home`.
- Produces:
  - `GET my-homes/{lease}` `tenant.leases.show` (tenant stack, never `landlord.context`) rendering `tenant/lease` with `home` (Home fields + `terminated_on`), `account`, `invoices` (no actions), `payments` (no note, proof, recorder or reversal reason)
  - 404 unless the lease's tenant record is linked to the signed-in user (`tenants.user_id`)

- [ ] **Step 1: Write the failing tests**

Create `tests/Feature/Payments/TenantLeasePageTest.php`:

```php
<?php

namespace Tests\Feature\Payments;

use App\Models\User;
use App\Modules\Billing\Actions\GenerateInvoices;
use App\Modules\Identity\Enums\Role;
use App\Modules\Payments\Actions\RecordOfflinePayment;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\CreatesLandlords;
use Tests\TestCase;

class TenantLeasePageTest extends TestCase
{
    use CreatesLandlords, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-15 10:00:00', 'Africa/Lagos'));
    }

    private function tenantUser(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::Tenant->value);
        $user->switchRole(Role::Tenant);

        return $user;
    }

    /**
     * @return array{User, Lease}
     */
    private function linkedLease(): array
    {
        $user = $this->tenantUser();
        $landlord = $this->createLandlord();
        $tenant = Tenant::factory()->for($landlord)->create(['user_id' => $user->id]);
        $lease = Lease::factory()
            ->for(Unit::factory()->for(Property::factory()->for($landlord)->create(['name' => 'Palm Court'])))
            ->for($tenant)
            ->create();

        return [$user, $lease];
    }

    public function test_tenant_sees_balance_invoices_and_payments_of_their_lease(): void
    {
        [$user, $lease] = $this->linkedLease();
        app(GenerateInvoices::class)->handle($lease);
        app(RecordOfflinePayment::class)->handle($lease, Money::of(20_000_000, 'NGN'), CarbonImmutable::parse('2027-01-10'), 'Internal note', null, $lease->tenant->landlord->owner);

        $this->actingAs($user)->get(route('tenant.leases.show', $lease))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('tenant/lease')
                ->where('home.lease_id', $lease->id)
                ->where('home.property_name', 'Palm Court')
                ->where('account.balance.amount', 100_000_000)
                ->has('invoices', 1)
                ->where('invoices.0.can_void', false)
                ->has('payments', 1)
                ->where('payments.0.note', null)
                ->where('payments.0.recorded_by', null)
                ->where('payments.0.has_proof', false)
                ->where('payments.0.can_reverse', false));
    }

    public function test_other_users_and_roles_cannot_see_the_lease(): void
    {
        [, $lease] = $this->linkedLease();
        [$otherTenant] = $this->linkedLease();

        $this->actingAs($otherTenant)->get(route('tenant.leases.show', $lease))->assertNotFound();
        $this->actingAs($lease->tenant->landlord->owner)->get(route('tenant.leases.show', $lease))->assertForbidden();
    }
}
```

In `tests/Feature/RouteInventoryTest.php`:
- add `use App\Modules\Payments\Http\Controllers\TenantLeaseController;`
- add `TenantLeaseController::class => 'active.role:tenant',` to `OUTSIDE_LANDLORD_CONTEXT`
- add to `$expected` in `test_phase_3a_routes_exist_with_their_guards`:

```php
            'tenant.leases.show' => ['auth', 'phone.verified', 'active.role:tenant'],
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test --env=testing tests/Feature/Payments/TenantLeasePageTest.php tests/Feature/RouteInventoryTest.php`
Expected: FAIL (route not defined).

- [ ] **Step 3: Backend**

`app/Modules/Payments/Http/Controllers/TenantLeaseController.php`:

```php
<?php

namespace App\Modules\Payments\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Presenters\AccountRows;
use App\Modules\Payments\Queries\LeaseAccountSummary;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Read-only lease account for the signed-in tenant. Scoped strictly by tenants.user_id; 404 otherwise.
 */
class TenantLeaseController extends Controller
{
    public function __invoke(Request $request, Lease $lease, LeaseAccountSummary $summary): Response
    {
        /** @var User $user */
        $user = $request->user();

        $owns = Tenant::query()->whereKey($lease->tenant_id)->where('user_id', $user->id)->exists();
        abort_unless($owns, 404);

        $lease->load(['tenant.landlord', 'unit.property']);

        return Inertia::render('tenant/lease', [
            'home' => [
                'lease_id' => $lease->id,
                'landlord_name' => $lease->tenant->landlord->display_name,
                'property_name' => $lease->unit->property->name,
                'property_address' => $lease->unit->property->address,
                'unit_label' => $lease->unit->label,
                'starts_on' => $lease->starts_on->toDateString(),
                'ends_on' => $lease->ends_on->toDateString(),
                'terminated_on' => $lease->terminated_on?->toDateString(),
                'rent' => $lease->rent,
                'period_label' => $lease->period->label(),
                'status' => $lease->status->value,
                'status_label' => $lease->status->label(),
            ],
            'account' => $summary->for($lease),
            'invoices' => Invoice::query()
                ->where('lease_id', $lease->id)
                ->with('lines')
                ->orderByDesc('due_on')
                ->orderByDesc('id')
                ->get()
                ->map(fn (Invoice $invoice) => AccountRows::invoice($invoice, canManage: false))
                ->all(),
            'payments' => Payment::query()
                ->where('lease_id', $lease->id)
                ->orderByDesc('paid_on')
                ->orderByDesc('id')
                ->get()
                ->map(fn (Payment $payment) => AccountRows::payment($payment, internal: false, canReverse: false))
                ->all(),
        ]);
    }
}
```

`app/Modules/Payments/routes-tenant.php`:

```php
<?php

use App\Modules\Payments\Http\Controllers\TenantLeaseController;
use Illuminate\Support\Facades\Route;

// Tenant-role routes. Never behind landlord.context; scoped by tenants.user_id.
Route::get('my-homes/{lease}', TenantLeaseController::class)
    ->whereNumber('lease')
    ->name('tenant.leases.show');
```

Replace `app/Modules/Payments/PaymentsServiceProvider.php`:

```php
<?php

namespace App\Modules\Payments;

use App\Modules\Billing\Events\InvoicesIssued;
use App\Modules\Payments\Listeners\AllocateAfterInvoicesIssued;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Policies\PaymentPolicy;
use App\Modules\Portfolio\PortfolioServiceProvider;
use App\Modules\Tenancy\TenancyServiceProvider;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class PaymentsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Gate::policy(Payment::class, PaymentPolicy::class);

        // Stable alias for append-only journals.reference_type (never a class name).
        Relation::morphMap(['payment' => Payment::class]);

        Event::listen(InvoicesIssued::class, AllocateAfterInvoicesIssued::class);

        Route::middleware(PortfolioServiceProvider::LANDLORD_MIDDLEWARE)->group(__DIR__.'/routes.php');
        Route::middleware(TenancyServiceProvider::TENANT_MIDDLEWARE)->group(__DIR__.'/routes-tenant.php');
    }
}
```

- [ ] **Step 4: Frontend**

`resources/js/pages/tenant/lease.tsx`:

```tsx
import { Head } from '@inertiajs/react';
import AccountSummary from '@/components/billing/account-summary';
import InvoiceList from '@/components/billing/invoice-list';
import PaymentList from '@/components/billing/payment-list';
import Heading from '@/components/heading';
import { formatMoney } from '@/lib/money';
import { homes as homesRoute } from '@/routes/tenant';
import type { Home, InvoiceRow, LeaseAccount, PaymentRow } from '@/types';

type Props = {
    home: Home & { terminated_on: string | null };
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
                        {home.starts_on} to {home.ends_on}
                        {home.terminated_on &&
                            `. Your last day: ${home.terminated_on}`}
                    </p>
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

In `resources/js/pages/tenant/homes.tsx`:
- change the first import to `import { Head, Link } from '@inertiajs/react';` and add `import { show as showLease } from '@/routes/tenant/leases';`
- add as the last child of `CardContent`:

```tsx
                                    <Link
                                        href={showLease(home.lease_id)}
                                        className="inline-block pt-2 font-medium hover:underline"
                                    >
                                        Invoices and payments
                                    </Link>
```

- [ ] **Step 5: Wayfinder, frontend checks, tests**

```bash
php artisan wayfinder:generate --with-form
npx tsc --noEmit
npx vp check resources/js/pages/tenant/lease.tsx resources/js/pages/tenant/homes.tsx
php artisan test --env=testing tests/Feature/Payments tests/Feature/Tenancy tests/Feature/RouteInventoryTest.php
```

Expected: no errors; tests PASS.

- [ ] **Step 6: Full suite, lint, analyse, commit**

```bash
php artisan test --env=testing
vendor/bin/pint --dirty
vendor/bin/phpstan analyse --memory-limit=1G
git add app/Modules/Payments resources/js tests/Feature
git commit -m "feat(tenant): read-only lease page with balance, invoices and payments"
```

---

### Task 13: Cancel a mistaken lease

Pending Margaret, decision 7. Lives in `Payments` because it checks payments and voids invoices (Tenancy may not import either). Cancelling voids invoices, so it needs both lease and charge powers.

**Files:**
- Create: `app/Modules/Payments/Actions/CancelLease.php`, `app/Modules/Payments/Exceptions/LeaseNotCancellableException.php`, `app/Modules/Payments/Http/Controllers/LeaseCancellationController.php`, `tests/Feature/Payments/CancelLeaseTest.php`
- Modify: `app/Modules/Tenancy/Policies/LeasePolicy.php`, `app/Modules/Payments/routes.php`, `app/Modules/Payments/Http/Controllers/LeaseAccountController.php`, `resources/js/pages/leases/show.tsx`, `tests/Feature/RouteInventoryTest.php`
- Test: `tests/Feature/Payments/CancelLeaseTest.php`, `tests/Feature/RouteInventoryTest.php`

**Interfaces:**
- Consumes: `Lease::isCancelled()`, `Lease::firstPeriodEnd()` (Task 3), `VoidInvoice::handle(Invoice, User): Invoice`, `Payment`, `PaymentStatus`, `Invoice`, `InvoiceStatus`, `AuditLogger`, `LandlordAccess::forUser()`, overlap rule from Task 3 (zero-length leases never block), `LeaseSchedule` (no periods when last day < start), cancelled-lease guards on payment/charge `create` (Task 7), `ConfirmAction`.
- Produces:
  - `LeasePolicy::cancel(User, Lease): bool`: owner, or manager with `tenants.view` + `leases.manage` + `charges.manage` on the lease's property
  - `CancelLease::handle(Lease, User $by): list<int>` (voided invoice ids). Refuses with `LeaseNotCancellableException`: `This lease is already cancelled.`, `Only a lease that has not started or is still in its first rent period can be cancelled.` (today > `firstPeriodEnd()`), `Reverse this lease's payments before cancelling it.`
  - `POST leases/{lease}/cancel` `leases.cancel` (landlord stack): redirects to `tenants.show`, errors under `lease`, audit `lease.cancelled` (`AuditLogger`, owners and managers)
  - lease page prop `can.cancel: bool` (policy + window + no succeeded payments + not cancelled)

- [ ] **Step 1: Write the failing tests**

Create `tests/Feature/Payments/CancelLeaseTest.php`:

```php
<?php

namespace Tests\Feature\Payments;

use App\Modules\Admin\Models\AuditLog;
use App\Modules\Billing\Enums\InvoiceStatus;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Payments\Actions\RecordOfflinePayment;
use App\Modules\Payments\Actions\ReversePayment;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\ManagerScope;
use App\Modules\Portfolio\Models\Landlord;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\AssertsLedgerInvariants;
use Tests\Concerns\CreatesLandlords;
use Tests\Concerns\CreatesManagers;
use Tests\TestCase;

class CancelLeaseTest extends TestCase
{
    use AssertsLedgerInvariants, CreatesLandlords, CreatesManagers, RefreshDatabase;

    private Landlord $landlord;

    private Unit $unit;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-15 10:00:00', 'Africa/Lagos'));
        $this->landlord = $this->createLandlord();
        $this->unit = Unit::factory()->for(Property::factory()->for($this->landlord))->create();
        $this->tenant = Tenant::factory()->for($this->landlord)->create();
    }

    /**
     * An upcoming annual lease created through the app, so its first invoice is issued (lead time 30 days).
     */
    private function createLease(string $rent = '1,000,000'): Lease
    {
        $this->actingAs($this->landlord->owner)->post(route('leases.store'), [
            'unit_id' => $this->unit->id, 'tenant_id' => $this->tenant->id, 'starts_on' => '2027-02-01',
            'ends_on' => '2028-01-31', 'period' => 'annual', 'rent' => $rent,
        ])->assertSessionHasNoErrors();

        return Lease::query()->where('unit_id', $this->unit->id)->latest('id')->firstOrFail();
    }

    public function test_owner_cancels_a_mistaken_lease_and_creates_it_again(): void
    {
        $lease = $this->createLease('100,000');
        $invoice = Invoice::query()->where('lease_id', $lease->id)->firstOrFail();

        $this->actingAs($this->landlord->owner)->post(route('leases.cancel', $lease))
            ->assertRedirect(route('tenants.show', $this->tenant))
            ->assertSessionHasNoErrors();

        $lease->refresh();
        $this->assertSame(LeaseStatus::Ended, $lease->status);
        $this->assertSame('2027-01-31', $lease->terminated_on?->toDateString());
        $this->assertTrue($lease->isCancelled());
        $this->assertSame(InvoiceStatus::Void, $invoice->fresh()?->status);
        $this->assertLeaseLedgerMatchesInvoices($lease);
        $log = AuditLog::query()->where('action', 'lease.cancelled')->firstOrFail();
        $this->assertSame([$invoice->id], $log->after['voided_invoice_ids'] ?? null);

        // A cancelled lease takes no payments or charges.
        $this->actingAs($this->landlord->owner)->post(route('payments.store', $lease), [
            'amount' => '1,000', 'paid_on' => '2027-01-15', 'idempotency_key' => (string) Str::uuid(),
        ])->assertForbidden();
        $this->actingAs($this->landlord->owner)->post(route('invoices.store', $lease), [
            'name' => 'Fee', 'amount' => '1,000', 'idempotency_key' => (string) Str::uuid(),
        ])->assertForbidden();

        $replacement = $this->createLease('1,000,000');
        $this->assertNotSame($lease->id, $replacement->id);
        $this->assertSame(LeaseStatus::Upcoming, $replacement->status);
        $this->assertSame(1, Invoice::query()->where('lease_id', $replacement->id)->count());

        $this->actingAs($this->landlord->owner)->post(route('leases.cancel', $lease))
            ->assertSessionHasErrors(['lease' => 'This lease is already cancelled.']);
    }

    public function test_a_lease_with_succeeded_payments_cannot_be_cancelled_until_they_are_reversed(): void
    {
        $lease = $this->createLease();
        $owner = $this->landlord->owner;
        $payment = app(RecordOfflinePayment::class)->handle($lease, Money::of(1000, 'NGN'), CarbonImmutable::parse('2027-01-15'), null, null, $owner);

        $this->actingAs($owner)->get(route('leases.show', $lease))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.cancel', false));
        $this->actingAs($owner)->post(route('leases.cancel', $lease))
            ->assertSessionHasErrors(['lease' => "Reverse this lease's payments before cancelling it."]);
        $this->assertFalse($lease->fresh()?->isCancelled());

        app(ReversePayment::class)->handle($payment, 'Wrong lease', $owner);

        $this->actingAs($owner)->get(route('leases.show', $lease))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.cancel', true));
        $this->actingAs($owner)->post(route('leases.cancel', $lease))->assertSessionHasNoErrors();
        $this->assertTrue($lease->fresh()?->isCancelled());
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    public function test_only_upcoming_leases_or_leases_in_their_first_period_can_be_cancelled(): void
    {
        $inFirstPeriod = Lease::factory()->for(Unit::factory()->for(Property::factory()->for($this->landlord)))->create([
            'starts_on' => '2027-01-01', 'ends_on' => '2027-12-31', 'period' => LeasePeriod::Monthly,
        ]);
        $pastFirstPeriod = Lease::factory()->for(Unit::factory()->for(Property::factory()->for($this->landlord)))->create([
            'starts_on' => '2026-11-01', 'ends_on' => '2027-10-31', 'period' => LeasePeriod::Monthly,
        ]);
        $owner = $this->landlord->owner;

        $this->actingAs($owner)->get(route('leases.show', $pastFirstPeriod))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.cancel', false));
        $this->actingAs($owner)->post(route('leases.cancel', $pastFirstPeriod))
            ->assertSessionHasErrors(['lease' => 'Only a lease that has not started or is still in its first rent period can be cancelled.']);
        $this->assertFalse($pastFirstPeriod->fresh()?->isCancelled());

        $this->actingAs($owner)->post(route('leases.cancel', $inFirstPeriod))->assertSessionHasNoErrors();
        $this->assertTrue($inFirstPeriod->fresh()?->isCancelled());
    }

    public function test_managers_need_leases_manage_and_charges_manage(): void
    {
        $lease = $this->createLease();
        $leasesOnly = $this->createManager($this->landlord, ManagerScope::All, [LandlordPermission::TenantsView, LandlordPermission::LeasesManage])->manager;
        $chargesOnly = $this->createManager($this->landlord, ManagerScope::All, [LandlordPermission::TenantsView, LandlordPermission::ChargesManage])->manager;
        $both = $this->createManager($this->landlord, ManagerScope::All, [LandlordPermission::TenantsView, LandlordPermission::LeasesManage, LandlordPermission::ChargesManage])->manager;

        $this->actingAs($leasesOnly)->post(route('leases.cancel', $lease))->assertForbidden();
        $this->actingAs($chargesOnly)->post(route('leases.cancel', $lease))->assertForbidden();
        $this->assertFalse($lease->fresh()?->isCancelled());

        $this->actingAs($both)->post(route('leases.cancel', $lease))->assertSessionHasNoErrors();
        $this->assertSame($both->id, AuditLog::query()->where('action', 'lease.cancelled')->firstOrFail()->actor_user_id);
    }
}
```

In `tests/Feature/RouteInventoryTest.php` add to `$expected` in `test_phase_3a_routes_exist_with_their_guards`:

```php
            'leases.cancel' => $landlordStack,
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test --env=testing tests/Feature/Payments/CancelLeaseTest.php tests/Feature/RouteInventoryTest.php`
Expected: FAIL (route `leases.cancel` not defined).

- [ ] **Step 3: Implement**

In `app/Modules/Tenancy/Policies/LeasePolicy.php` add:

```php
    /**
     * Cancelling voids the lease's invoices, so it needs the charge power (void) on top of the lease power.
     */
    public function cancel(User $user, Lease $lease): bool
    {
        $scope = $this->access->forUser($user);

        return $scope !== null
            && $scope->grants(LandlordPermission::TenantsView)
            && $scope->grants(LandlordPermission::LeasesManage)
            && $scope->grants(LandlordPermission::ChargesManage)
            && $scope->includes($lease->landlord_id, $lease->unit->property_id);
    }
```

`app/Modules/Payments/Exceptions/LeaseNotCancellableException.php`:

```php
<?php

namespace App\Modules\Payments\Exceptions;

use RuntimeException;

final class LeaseNotCancellableException extends RuntimeException {}
```

`app/Modules/Payments/Actions/CancelLease.php`:

```php
<?php

namespace App\Modules\Payments\Actions;

use App\Models\User;
use App\Modules\Billing\Actions\VoidInvoice;
use App\Modules\Billing\Enums\InvoiceStatus;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\LeaseNotCancellableException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Models\Lease;
use App\Support\BusinessDate;
use Illuminate\Support\Facades\DB;

/**
 * Undo a lease created by mistake: void its invoices (normal void journals) and make it zero-length
 * (terminated_on = starts_on - 1 day), all in one transaction. Only while the lease is upcoming or still in its
 * first rent period and has no succeeded payments, so it cannot be used to write off arrears.
 */
final class CancelLease
{
    public function __construct(private readonly VoidInvoice $voidInvoice) {}

    /**
     * @return list<int> ids of the invoices voided
     */
    public function handle(Lease $lease, User $by): array
    {
        return DB::transaction(function () use ($lease, $by): array {
            $locked = Lease::query()->whereKey($lease->id)->lockForUpdate()->firstOrFail();

            if ($locked->isCancelled()) {
                throw new LeaseNotCancellableException('This lease is already cancelled.');
            }

            if (BusinessDate::today()->toDateString() > $locked->firstPeriodEnd()->toDateString()) {
                throw new LeaseNotCancellableException('Only a lease that has not started or is still in its first rent period can be cancelled.');
            }

            $hasPayments = Payment::query()
                ->where('lease_id', $locked->id)
                ->where('status', PaymentStatus::Succeeded->value)
                ->exists();

            if ($hasPayments) {
                throw new LeaseNotCancellableException("Reverse this lease's payments before cancelling it.");
            }

            // No succeeded payments means no allocations, so every remaining invoice is unpaid and voidable.
            $voided = [];

            foreach (Invoice::query()->where('lease_id', $locked->id)->where('status', '!=', InvoiceStatus::Void->value)->orderBy('id')->get() as $invoice) {
                $this->voidInvoice->handle($invoice, $by);
                $voided[] = $invoice->id;
            }

            $locked->forceFill([
                'status' => LeaseStatus::Ended,
                'ended_at' => now(),
                'terminated_on' => $locked->starts_on->subDay(),
            ])->save();

            $lease->refresh();

            return $voided;
        });
    }
}
```

`app/Modules/Payments/Http/Controllers/LeaseCancellationController.php`:

```php
<?php

namespace App\Modules\Payments\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Admin\Audit\AuditLogger;
use App\Modules\Payments\Actions\CancelLease;
use App\Modules\Payments\Exceptions\LeaseNotCancellableException;
use App\Modules\Tenancy\Models\Lease;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

class LeaseCancellationController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function __invoke(Request $request, Lease $lease, CancelLease $cancelLease): RedirectResponse
    {
        Gate::authorize('cancel', $lease);

        /** @var User $user */
        $user = $request->user();
        $before = ['status' => $lease->status->value, 'terminated_on' => $lease->terminated_on?->toDateString()];

        try {
            $voided = $cancelLease->handle($lease, $user);
        } catch (LeaseNotCancellableException $e) {
            return back()->withErrors(['lease' => $e->getMessage()]);
        }

        $this->audit->record('lease.cancelled', $lease, $before, [
            'status' => $lease->status->value,
            'terminated_on' => $lease->terminated_on?->toDateString(),
            'voided_invoice_ids' => $voided,
        ], $lease->landlord_id);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Lease cancelled. Its unpaid invoices were voided.']);

        return to_route('tenants.show', $lease->tenant_id);
    }
}
```

In `app/Modules/Payments/routes.php` add `use App\Modules\Payments\Http\Controllers\LeaseCancellationController;` and:

```php
Route::post('leases/{lease}/cancel', LeaseCancellationController::class)
    ->whereNumber('lease')
    ->name('leases.cancel');
```

In `app/Modules/Payments/Http/Controllers/LeaseAccountController.php` add `use App\Modules\Payments\Enums\PaymentStatus;`, and next to the other `$can*` variables:

```php
        $canCancel = Gate::allows('cancel', $lease)
            && ! $lease->isCancelled()
            && BusinessDate::today()->toDateString() <= $lease->firstPeriodEnd()->toDateString()
            && ! Payment::query()->where('lease_id', $lease->id)->where('status', PaymentStatus::Succeeded->value)->exists();
```

and add `'cancel' => $canCancel,` to the `can` array.

In `resources/js/pages/leases/show.tsx`:
- add `cancel: boolean;` to `can` in `Props`, and add `import { cancel } from '@/routes/leases';`
- show lease errors under the heading: add `<InputError message={errors.lease} />` after the `billing_starts_on` paragraph
- add as the last child of the header button group (`<div className="flex gap-2">`):

```tsx
                        {can.cancel && (
                            <ConfirmAction
                                form={cancel.form(lease.id)}
                                triggerLabel="Cancel lease"
                                variant="outline"
                                title="Cancel this lease?"
                                description="Use this for a lease created by mistake. Its unpaid invoices are voided and the unit is free for a corrected lease with the same dates. This cannot be undone."
                                confirmLabel="Cancel lease"
                                testId="cancel-lease"
                            />
                        )}
```

- [ ] **Step 4: Run tests to verify they pass**

```bash
php artisan wayfinder:generate --with-form
php artisan test --env=testing tests/Feature/Payments tests/Feature/Tenancy tests/Feature/RouteInventoryTest.php
npx tsc --noEmit
npx vp check resources/js/pages/leases/show.tsx
```

Expected: PASS; no type or lint errors.

- [ ] **Step 5: Full suite, lint, analyse, commit**

```bash
php artisan test --env=testing
vendor/bin/pint --dirty
vendor/bin/phpstan analyse --memory-limit=1G
git add app/Modules resources/js tests/Feature
git commit -m "feat(leases): cancel a mistaken lease, voiding its unpaid invoices"
```

---

### Task 14: Ledger invariant suite and final verification

**Files:**
- Create: `tests/Feature/Payments/LedgerInvariantTest.php`
- Test: `tests/Feature/Payments/LedgerInvariantTest.php`, whole suite

**Interfaces:**
- Consumes: `AssertsLedgerInvariants::assertLeaseLedgerMatchesInvoices()`, `GenerateInvoices`, `RecordOfflinePayment` (with idempotency keys), `ReversePayment`, `CreateOneOffCharge`, `VoidInvoice`, `EndLease` (set/move the last day), `LeaseAccounts::receivableBalance()`, `ChargeTemplate::newFor()`.
- Produces: a seeded randomized scenario proving, after every operation, that every journal balances, receivable == open invoice balances - unallocated credit, denormalized amounts and statuses agree with their parts, credit never coexists with unpaid invoices, and reversed payments hold no allocations; it also replays idempotency keys (no second write), moves the last day, and finally unwinds every payment and invoice back to a zero receivable.

- [ ] **Step 1: Write the test**

Create `tests/Feature/Payments/LedgerInvariantTest.php`:

```php
<?php

namespace Tests\Feature\Payments;

use App\Models\User;
use App\Modules\Billing\Accounting\LeaseAccounts;
use App\Modules\Billing\Actions\CreateOneOffCharge;
use App\Modules\Billing\Actions\GenerateInvoices;
use App\Modules\Billing\Actions\VoidInvoice;
use App\Modules\Billing\Models\ChargeTemplate;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Payments\Actions\RecordOfflinePayment;
use App\Modules\Payments\Actions\ReversePayment;
use App\Modules\Payments\Models\Payment;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Actions\EndLease;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\AssertsLedgerInvariants;
use Tests\Concerns\CreatesLandlords;
use Tests\TestCase;

class LedgerInvariantTest extends TestCase
{
    use AssertsLedgerInvariants, CreatesLandlords, RefreshDatabase;

    /**
     * @return array<string, array{int}>
     */
    public static function seeds(): array
    {
        return ['seed 20261208' => [20261208], 'seed 7' => [7], 'seed 424242' => [424242]];
    }

    /**
     * If a coverage count at the end fails for a seed, change the seed. Never weaken the invariant assertions.
     */
    #[DataProvider('seeds')]
    public function test_random_operations_keep_the_ledger_and_invoices_consistent(int $seed): void
    {
        mt_srand($seed);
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
        $reversals = 0;
        $keys = [];

        for ($day = 0; $day < 150; $day++) {
            $today = $start->addDays($day);
            $this->travelTo($today);
            $date = CarbonImmutable::parse($today->toDateString());

            app(GenerateInvoices::class)->handle($lease);

            $roll = mt_rand(1, 12);

            if ($roll <= 2) {
                // One in four submissions replays an earlier form (double click / retry): no second write.
                $replay = $keys !== [] && mt_rand(1, 4) === 1;
                $key = $replay ? $keys[mt_rand(0, count($keys) - 1)] : (string) Str::uuid();
                $before = Payment::count();
                app(RecordOfflinePayment::class)->handle(
                    $lease,
                    Money::of(mt_rand(1, 1_200) * 10_000, 'NGN'),
                    $date->subDays(mt_rand(0, 20)),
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
                app(CreateOneOffCharge::class)->handle($lease, 'Repair', Money::of(mt_rand(1, 500) * 10_000, 'NGN'), $date->addDays(mt_rand(0, 30)));
            } elseif ($roll === 5) {
                $this->voidRandomUnpaidInvoice($owner);
            } elseif ($roll === 6) {
                // Set or move the last day (today or later); billing follows it from the next generation.
                $lastDay = $date->addDays(mt_rand(0, 200));
                $endsOn = $lease->ends_on->toDateString();
                app(EndLease::class)->handle($lease->fresh() ?? $lease, $lastDay->toDateString() > $endsOn ? CarbonImmutable::parse($endsOn) : $lastDay);
            }

            $this->assertLeaseLedgerMatchesInvoices($lease);
        }

        $this->assertGreaterThan(4, Invoice::query()->where('kind', 'period')->count());
        $this->assertGreaterThan(4, Payment::count());
        $this->assertGreaterThan(0, $reversals);

        // Unwind everything: reverse every payment, then void every invoice (now all unpaid). The receivable
        // must return to exactly zero and every invariant must still hold.
        foreach (Payment::query()->where('status', 'succeeded')->orderBy('id')->get() as $payment) {
            app(ReversePayment::class)->handle($payment, 'Unwind', $owner);
        }
        foreach (Invoice::query()->where('status', '!=', 'void')->orderBy('id')->get() as $invoice) {
            app(VoidInvoice::class)->handle($invoice, $owner);
        }

        $this->assertTrue(app(LeaseAccounts::class)->receivableBalance($lease)->isZero());
        $this->assertLeaseLedgerMatchesInvoices($lease);
    }

    private function reverseRandomPayment(User $owner): int
    {
        $payments = Payment::query()->where('status', 'succeeded')->orderBy('id')->get();

        if ($payments->isEmpty()) {
            return 0;
        }

        app(ReversePayment::class)->handle($payments[mt_rand(0, $payments->count() - 1)], 'Scenario', $owner);

        return 1;
    }

    private function voidRandomUnpaidInvoice(User $owner): void
    {
        $invoices = Invoice::query()->where('status', 'open')->where('paid_amount', 0)->orderBy('id')->get();

        if ($invoices->isNotEmpty()) {
            app(VoidInvoice::class)->handle($invoices[mt_rand(0, $invoices->count() - 1)], $owner);
        }
    }
}
```

- [ ] **Step 2: Run it**

Run: `php artisan test --env=testing tests/Feature/Payments/LedgerInvariantTest.php`
Expected: PASS for all three seeds. A failure here is a real bug in Tasks 4 to 6 or 13: debug it with superpowers:systematic-debugging (print the day, roll and the failing assertion message), fix the production code, keep the test.

- [ ] **Step 3: Final verification**

```bash
php artisan test --env=testing
vendor/bin/phpstan analyse --memory-limit=1G
vendor/bin/pint --test
php artisan wayfinder:generate --with-form
npx tsc --noEmit
npx vp check resources/js
npm run build
php artisan migrate --pretend
```

Expected: all tests PASS; Larastan clean; Pint reports nothing; no TS or lint errors; build succeeds; `migrate --pretend` lists only migrations `000010` to `000013` as pending on a local database at Phase 2b state.

- [ ] **Step 4: Manual smoke (local)**

```bash
php artisan migrate
php artisan invoices:generate
```

Then in the browser as a landlord: create a backdated lease with "Tenant has paid for the current period" selected (first invoice is for the next period), cancel a lease created by mistake and re-create it with the same start, set a future last day on a lease and check it stays active, open the lease page from the tenant page, add dues, add a one-off charge, record a payment with a PDF proof, open the proof, reverse the payment with a reason, void an unpaid invoice, open Payments in the sidebar, filter and download the CSV. As the linked tenant: My homes, "Invoices and payments". Expected: balances on the lease page always equal unpaid invoices minus unused credit.

- [ ] **Step 5: Commit**

```bash
git add tests/Feature/Payments/LedgerInvariantTest.php
git commit -m "test(ledger): randomized invariant suite over billing and payments"
```

---

## Self-review notes

- Spec coverage: 4 Billing (templates for dues, invoices, lines, one-off), 4 Payments (offline subset; provider columns deferred to Phase 4), 4 Ledger (accounts, append-only entries, balanced journals), 5.4 (daily job, lead days, idempotent unique, ledger posting), 5.6 (offline record with proof, permission), 5.7 (allocation order, offline overpayment credit), 10 (journal balance, displayed balance == ledger, allocation order, idempotent generation, policy and tenant isolation tests). 5.8 is 3b.
- Deferred 2a items closed here: early-ended lease (`terminated_on`) and the overlap check including ended leases; typed money cap; `toDecimalString(PHP_INT_MIN)`. `MoneyCast::set(null)` is not needed (no nullable money columns in 3a) and stays deferred.
- Names used across tasks: `LeaseAccounts::receivable|payable|receivableBalance`, `IssueInvoice::handle`, `InvoiceLineData`, `GenerateInvoices::handle`, `InvoicesIssued::$leaseId`, `AllocateLeasePayments::handle(int)`, `RecordOfflinePayment::PROOF_DISK`, `AccountRows::invoice|payment|template`, policy ability `voidInvoice`, routes `invoices.mark-void`, `payments.csv`, `tenant.leases.show`, `leases.cancel`, `BillingStart::{LeaseStart,CurrentPeriod,NextPeriod}`, `LeasePeriod::currentStart|firstStartAfter|isPeriodStart`, `Lease::lastDay|isCancelled`, `idempotency_key` on `payments.store` and `invoices.store`.
