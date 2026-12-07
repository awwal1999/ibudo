# Phase 1: deferred review items

Collected from task reviews and the final review. Pick up when planning the phase named.

## Phase 2 (Portfolio + Tenancy)
- Throttle message shows raw seconds ("86400 seconds"); format as minutes/hours.
- Reset page: show masked phone the code was sent to (also clarifies multi-tab case).
- TestCase still seeds RolesSeeder, so roles-migration test proves nothing; drop `$seed` from TestCase.
- DatabaseSeeder not idempotent (second `db:seed` violates unique phone); use firstOrCreate.
- `seed_roles` migration calls live RolesSeeder; inline role list once the seeder grows (permissions).
- Add gitignored `.env.testing` (DB_DATABASE=landlord_testing): `migrate:fresh --env=testing` otherwise hits the dev DB.
- Manager per-landlord permissions live in manager_assignments (spatie teams=false).
- Invite acceptance must never auto-link to an unverified account (phone squatting).
- User deletion policy: kit hard-deletes users; spec wants anonymize. Decide with audit_logs actor FK (`nullOnDelete`).
- EnsurePhoneIsVerified redirects JSON requests (kit returns 409).
- Audit before/after redaction convention for first real audited writes.
- Redis in docker-compose.

## Phase 3 (Ledger + Billing)
- Money: integer overflow guard, tests for subtract/greaterThan currency mismatch and negative bps.

## Phase 6 (Notifications / Termii)
- Global SMS cost cap; queue SMS sends (also equalizes reset timing).
- Release resend throttle key if provider send fails; provider exceptions in Registered listener.
- Prune expired phone_otps rows.

## Phase 7 (Admin)
- Support/admin unlock for phones locked by OTP failure cap (deliberate lockout of reset is possible).
- Queue/console audit context: pass impersonator + ip explicitly.
- Postgres trigger to enforce audit_logs append-only.

## Phase 8 (Production)
- Shared atomic cache/rate-limiter store (Redis) in prod.
- Boot-time check for SMS_DRIVER=log in production (currently throws on first use).
- DUMMY_HASH cost must match BCRYPT_ROUNDS (add test/comment).
- Session invalidation after reset depends on database session driver (AuthenticateSession?).
- Phone unique race -> catch UniqueConstraintViolationException as validation error.
