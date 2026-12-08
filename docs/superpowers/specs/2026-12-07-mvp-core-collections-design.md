# MVP Design: Core + Collections (Ibudo)

Date: 2026-12-07
Status: Draft, pending user review

## 1. Goal

Give landlords one place to see properties, units and tenants and to collect rent and other dues. Tenants pay online (full or partial) or landlords record offline payments. Landlords can delegate to managers (agents). Internal staff operate the platform via an admin app.

Launch market: Nigeria. Architecture must allow other countries later (currency, payment provider, identity verification, SMS provider behind interfaces).

### Product roadmap (each sub-project gets its own spec)

1. **Core** (this spec): identity, landlords, properties, units, tenants, leases, managers, admin
2. **Collections** (this spec): rent and dues, invoices, payments, ledger, fees, notifications, overdue
3. Repairs: tenant reports damage; landlord self-handles or delegates to platform ops staff
4. Savings: tenants save toward renewal (needs licensed partner; platform does not hold funds)
5. Tenant records and verification: rent history, recommendations, ID and workplace checks

### Out of scope for MVP

Savings, repairs, tenant verification, WhatsApp channel, subscription billing, native mobile apps, launch in other countries, unit self-onboarding join links, property-wide split dues, proof-of-ownership landlord verification, platform-held funds and payouts.

## 2. Decisions

| Topic | Decision |
|---|---|
| Market | Nigeria first, multi-country capable via interfaces |
| Rent periods | Per unit/lease: annual, biannual, quarterly, monthly. Partial payments allowed |
| Money flow | Direct settlement to landlord via provider subaccount/split. Platform never holds funds in MVP. Platform-collect-then-payout possible later |
| Revenue | Configurable fee engine (percent, flat, subscription, tenant convenience fee). Launch with percent per payment |
| Managers | Assigned per landlord, scoped to all or selected properties, per-permission toggles. One manager login can serve multiple landlords |
| Tenant onboarding | Invite by phone/email, plus offline tenant records without accounts |
| Other dues | Recurring per unit (amount + frequency) and one-off charges |
| Notifications | Pluggable channels. Launch: email, in-app, SMS. WhatsApp later |
| Overdue | Reminders, optional per-lease late fee, overdue events recorded for tenant history |
| Landlord gating | Bank account resolved and name-matched, plus BVN or NIN check before payouts enabled |
| Admin | Internal staff roles (support, finance, ops) with separate permissions |
| Stack | Laravel 13, PHP 8.4, Inertia + React + shadcn/ui for all apps (no Filament), Postgres, Redis |

## 3. Architecture

Single Laravel 13 modular monolith on a DigitalOcean droplet.

```
app/Modules/
  Identity/       users, roles, permissions, invites, OTP, KYC
  Portfolio/      landlords, payout accounts, properties, units, manager assignments
  Tenancy/        tenants (incl. offline), leases
  Billing/        charge templates, invoices, invoice lines, late fees, allocation
  Payments/       provider interface + Paystack adapter, webhooks, offline payments
  Ledger/         double-entry entries, balances, reconciliation
  Fees/           fee plans, fee calculation
  Notifications/  channel interface + mail, database, SMS (Termii)
  Admin/          staff tools, impersonation, audit log
resources/js/
  apps/landlord/  apps/tenant/  apps/admin/
  components/     shared shadcn/ui components (tables, forms, filters)
```

Module rules:
- Each module exposes services/actions; other modules call those, not each other's models directly where avoidable.
- Country-specific behaviour lives behind interfaces: `PaymentProvider`, `IdentityVerifier`, `SmsProvider`, `BankResolver`. Bound per landlord country. Nigeria implementations: Paystack, a NIN/BVN provider (Dojah/Smile ID/Prembly; pick during planning), Termii.
- Money stored as integer minor units (kobo) plus ISO currency code. Value object `Money`. No floats.

Note: MVP binds `SmsProvider` globally via config and parses phones as NG; per-country binding deferred.

Infra: Postgres, Redis (queues, cache), Horizon, Laravel scheduler, Coolify on droplet, DO Spaces for backups and uploads.

## 4. Data model

### Identity
- `users`: id, name, phone (unique, primary login), email (nullable, unique), password, phone_verified_at, active_role, 2fa fields
- Roles (spatie/laravel-permission): `landlord`, `manager`, `tenant`, `staff_support`, `staff_finance`, `staff_ops`, `super_admin`. A user may hold several; active role chosen per session.
- Note: active role is persisted on `users.active_role` (applies across devices) for MVP.
- `invites`: id, inviter_user_id, phone/email, role, landlord_id, target_type/target_id (e.g. lease, manager assignment), token (hashed), expires_at, accepted_at
- `kyc_checks`: id, user_id, type (bvn/nin), provider, status (pending/passed/failed), masked_value, name_match_score, checked_at. Raw BVN/NIN never stored.

### Portfolio
- `landlords`: id, owner_user_id, display_name, country, currency, kyc_status, payouts_enabled (bool), fee_plan_id, invoice_lead_days (default 30)
- `payout_accounts`: id, landlord_id, bank_code, account_number (encrypted), resolved_name, provider, provider_subaccount_code, verified_at
- `properties`: id, landlord_id, name, address, type
- `units`: id, property_id, label, status (vacant/occupied)
- `manager_assignments`: id, manager_user_id, landlord_id, scope (all/selected), property_ids (pivot table `manager_assignment_property`), permissions (json array), revoked_at

Manager permission keys (initial): `tenants.view`, `tenants.create`, `tenants.edit`, `leases.manage`, `charges.manage`, `payments.view`, `payments.record_offline`, `reports.view`. Managers can never edit payout accounts, KYC, fee plans or other managers.

### Tenancy
- `tenants`: id, landlord_id, user_id (nullable; null = offline tenant), name, phone, email
- `leases`: id, unit_id, tenant_id, starts_on, ends_on, rent_amount, currency, period (annual/biannual/quarterly/monthly), status (upcoming/active/ended), late_fee_type (none/flat/percent), late_fee_value, late_fee_grace_days, late_fee_recurring (bool) (see 5.8)
- Invariant: a unit has at most one active lease.

### Billing
- `charge_templates`: id, lease_id, type (rent/dues), name, amount, frequency (matches lease period or own frequency), active
- `invoices`: id, lease_id, period_start, period_end, due_on, status (open/partially_paid/paid/overdue/void), total, currency
- `invoice_lines`: id, invoice_id, type (rent/dues/late_fee/one_off), name, amount, charge_template_id (nullable)
- One-off charges: landlord/manager adds an invoice line to a new standalone invoice for the lease.

### Payments
- `payments`: id, lease_id, tenant_id, method (online/offline), provider, provider_reference (unique), amount, platform_fee, provider_fee, currency, status (pending/succeeded/failed), paid_at, recorded_by_user_id (offline), proof_path (offline), raw_payload (json)
- `payment_allocations`: id, payment_id, invoice_line_id, amount
- `webhook_events`: id, provider, event_id/reference (unique), payload, processed_at, error

### Ledger
- `ledger_accounts`: id, owner_type/owner_id, kind (tenant_receivable, landlord_payable, platform_fee_revenue, provider_fee_expense, cash_offline), currency
- `ledger_entries`: id, journal_id, ledger_account_id, direction (debit/credit), amount, currency, reference_type/reference_id, posted_at. Append-only.
- `journals`: id, description, posted_at. Each journal's debits equal credits.

### Fees
- `fee_plans`: id, name, model (percent/flat/subscription/tenant_convenience), percent_bps, flat_amount, cap_amount, provider_fee_bearer (landlord/platform/tenant), active

### Cross-cutting
- `audit_logs`: id, actor_user_id, impersonator_user_id (nullable), landlord_id (nullable), action, subject_type/subject_id, before (json), after (json), ip, created_at
- `tenant_payment_events`: id, tenant_id, lease_id, invoice_id, kind (on_time/late/partial/overdue), days_late, amount, occurred_at

### Access rules
- All customer data scoped by `landlord_id`. Global query scope plus policies.
- Landlord: full access to own landlord records.
- Manager: only assigned landlords, only scoped properties, only granted permissions.
- Tenant: only own tenant records/leases/invoices/payments (via linked `user_id`).
- Staff: by staff role; all writes audited.

### Implementation notes (Phase 2a)
- Unit occupancy is derived from the active lease rather than a stored `units.status`.
- `units` and `leases` carry a denormalized `landlord_id` (with composite and single-column indexes for landlord scoping).
- Lease late-fee columns (`late_fee_*`) are deferred to Phase 3.
- Landlord scoping uses explicit `landlord_id` filters plus policies; a central visibility scope is planned for 2b.

## 5. Key flows

### 5.1 Landlord onboarding
1. Sign up with phone + password; verify phone by SMS OTP.
2. Create landlord profile (country NG, currency NGN, default fee plan assigned).
3. KYC: BVN or NIN check via `IdentityVerifier`; name must match profile (threshold configurable).
4. Payout account: bank + account number, resolved via `BankResolver`; resolved name must match KYC name. Create Paystack subaccount.
5. `payouts_enabled = true` only when KYC passed and payout account verified. Before that, landlord can set up properties/tenants and record offline payments but tenants cannot pay online.

### 5.2 Tenant onboarding
- Landlord/manager creates tenant + lease on a unit. Optional: send invite (SMS/email link). Tenant signs up or logs in, accepts; tenant record linked to user.
- Offline tenant: no invite; all payments recorded manually.

### 5.3 Manager assignment
- Landlord invites manager by phone/email with scope and permissions. Existing users accept into their account; manager sees a landlord switcher.
- Landlord can edit permissions or revoke anytime; revocation takes effect immediately.

### 5.4 Invoice generation
- Daily scheduled job: for each active lease, if next period starts within `invoice_lead_days`, create invoice with rent line plus active dues template lines. Idempotent (unique on lease + period_start).
- Ledger: debit tenant_receivable, credit landlord_payable for invoice total.

### 5.5 Online payment
1. Tenant picks an amount (any amount ≥ provider minimum, ≤ outstanding balance).
2. Fee engine computes platform fee from landlord's plan; stored on payment.
3. `PaymentProvider::initializeCharge` with landlord subaccount and split (platform fee to main account). Payment row created `pending`.
4. Tenant completes checkout. Webhook arrives: verify signature, store in `webhook_events` (dedupe), queue job.
5. Job re-verifies via provider API, marks payment `succeeded`, allocates, posts ledger, updates invoice statuses, sends receipt.
6. Fallback: job polls `pending` payments older than 15 minutes via verify API.

### 5.6 Offline payment
- Landlord/manager (with `payments.record_offline`) records amount, date, method note, optional proof upload. Allocated and posted to ledger the same way; no split or platform fee in MVP.

### 5.7 Allocation rule
- Oldest open invoice first (by due_on). Within an invoice: rent lines, then dues, then late fees, then one-off. Overpayment beyond outstanding balance is rejected for online; for offline, recorded as tenant credit (ledger) and applied to the next invoice.

### 5.8 Overdue
- Daily job: invoices past due_on and not paid become `overdue`; write `tenant_payment_events`.
- Late fee (per lease, off by default): flat or percent of overdue amount, grace days, once or recurring per period. Applied as invoice line, posted to ledger.
- Reminder schedule: 7 days before, 1 day before, on due date, then +1, +7, +30 days overdue.

### 5.9 Reconciliation
- Daily job pulls Paystack transactions/settlements for previous day, matches against payments and ledger. Mismatches create items in admin finance queue.

## 6. Fee engine

- Fee computed at payment initialization; stored on payment; plan changes never alter past payments.
- `percent`: fee = amount × percent_bps / 10000, capped at cap_amount if set. Rounded to nearest kobo, half up.
- `flat`: fixed fee per payment.
- `tenant_convenience`: fee added on top of the tenant's payment amount, not deducted from landlord.
- `subscription`: model stored, billing deferred to a later spec.
- `provider_fee_bearer` decides who absorbs Paystack's fee.
- Default launch plan: percent. **Exact percentage, cap and provider-fee bearer require sign-off (check with Margaret) before implementation.** Same applies to late-fee defaults.

## 7. Notifications

- `NotificationChannel` abstraction over Laravel notifications: `mail`, `database`, `sms` (Termii). WhatsApp added later as new channel.
- Events: invite sent, OTP, invoice issued, due reminders, overdue reminders, payment received (receipt), payment failed, payout account verified/failed, manager assigned/revoked.
- SMS limited to OTP, due/overdue reminders and receipts. User-level channel preferences (OTP not optional).
- All notifications queued, rate-limited per user, logged.

## 8. Apps and screens

### Tenant (mobile-first)
- Home: outstanding balance, next due date, Pay (custom amount)
- Invoices and receipts (PDF download), payment history
- Profile, notification preferences

### Landlord / Manager
- Dashboard: expected vs collected (month, year), overdue list, vacant units
- Properties > units > lease/tenant
- Tenants: invite, add offline, balance, history
- Charges: rent and dues templates, one-off charges, late-fee settings
- Payments: list with filters, record offline, CSV export
- Managers (landlord only): invite, scope, permissions, revoke
- Settings (landlord only): KYC, payout account, notification defaults
- Manager view: same app filtered by assignment, landlord switcher, actions hidden per permission

### Admin (staff)
- Users and landlords: search, suspend, impersonate (audited, visible banner, cannot change payout/KYC)
- Payments, failed webhooks, reconciliation queue, ledger lookup
- KYC review, fee plans, audit log viewer
- Staff management with roles support/finance/ops/super_admin

### Auth
- Phone + password, SMS OTP for phone verification and password reset. Email optional. 2FA (TOTP) required for staff.

## 9. Error handling

- Webhooks: invalid signature rejected 401 and logged; duplicate events ignored; processing failures retried with backoff, then surfaced in admin.
- Provider API down at checkout: tenant sees retry message; no payment row left in ambiguous state (pending rows expire after 24h if never verified).
- Subaccount creation failure: landlord payouts stay disabled, admin alerted.
- KYC provider failure: check marked `pending`, retried; landlord sees status.
- Ledger: posting happens in a DB transaction with the payment status change; unbalanced journal throws and rolls back.
- Notification send failure: retried; does not block payment processing.

## 10. Testing

- PHPUnit 12 (starter kit default). TDD for Billing, Ledger, Fees, allocation.
- Invariants: every journal balances; sum of ledger equals displayed balances; allocation order; fee rounding; idempotent invoice generation and webhook processing (replay same webhook, no double credit).
- Policy tests: manager scope and permission boundaries, tenant isolation, staff roles, impersonation limits.
- Paystack adapter tested with recorded fixture payloads; HTTP faked.
- Playwright smoke: landlord onboarding, invite tenant, tenant pays, receipt; record offline payment.

## 11. Security and compliance

- Encrypted casts for account numbers; masked BVN/NIN only.
- Rate limiting on login, OTP, invite acceptance.
- CSRF via Laravel/Inertia; strict policies on every controller action.
- Audit log on all manager and staff writes.
- NDPA: privacy policy, consent at signup, tenant data export, deletion requests anonymise personal data while retaining ledger records.

## 12. Deploy and ops

- DigitalOcean droplet (2 to 4 GB) with Coolify: app, Postgres, Redis, Horizon, scheduler.
- Daily Postgres backups to DO Spaces; uploads to Spaces.
- Sentry (errors), uptime monitor.
- GitHub Actions: Pint, Larastan, PHPUnit 12, frontend typecheck/build on PR; deploy on merge to main.

## 13. Open items (resolve during planning, not blockers for design)

- Default fee percent, cap, provider-fee bearer, late-fee defaults: needs Margaret's sign-off.
- KYC provider choice (Dojah vs Smile ID vs Prembly): compare price, accuracy, NDPA terms.
- Confirm Paystack split behaviour for bank-transfer payments (card checkout splits are documented).
- Product name: Ibudo (repo github.com/awwal1999/ibudo).
