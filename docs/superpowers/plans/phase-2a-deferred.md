# Phase 2a: deferred review items and Phase 2b readiness

Collected from Phase 2a task reviews and the final review. Pick up when planning the phase named.

## Decisions needed (business rules, check with Margaret)
- **Early-ended leases:** `EndLease` keeps the contract `ends_on`. Suggested: add nullable `terminated_on` set by EndLease; billing, arrears and overlap use `coalesce(terminated_on, ends_on)`. Must be decided before Phase 3 planning. Overlap check currently ignores ended leases (backdated/ended leases can overlap); fix together.
- **Manager powers (2b):** can managers create or edit properties and units? No `properties.*` permission key exists yet.
- **Manager tenant visibility (2b):** property-scoped managers see which tenants? (leased in scoped property / created by them / all under tenants.view)

## Phase 2b design notes (from final review)
1. Landlord routes: `active.role:landlord` -> `landlord,manager`. `ResolveCurrentLandlord` branches: owners lazy-create; managers pick landlord from session (switcher), re-checked each request against an assignment with `revoked_at IS NULL`. Managers never lazy-create a Landlord. Dashboard uses the same resolver (single `LandlordContext::resolve(Request)`).
2. `LandlordAccess` gains a property dimension: `allows(User, int $landlordId, LandlordPermission, ?int $propertyId = null)` or `allowsOn(User, Model, perm)`; load the assignment once per request (scoped service caches it).
3. Property/unit policies are owner-only; `view` must allow managers on scoped properties.
4. Central visibility scope (`Property::visibleTo($access)`, same for Unit/Tenant/Lease) applied to all list queries, LeaseController create/store lookups, TenantController::show leases, LandlordOverview.
5. `can.*` props per page; sidebar items gated by permission; shared `landlord` prop gains the list of accessible landlords for the switcher.
6. Tenant linking: tenant-role path via `tenants.user_id`, not through `landlord.context`; one user can be tenant of many landlords (phone unique per landlord only).
7. Audit manager actions on a landlord's behalf (actor_user_id, landlord_id).
8. Break Portfolio <-> Tenancy cycle: register `Unit::leases/activeLease` from TenancyServiceProvider via `resolveRelationUsing`, or move occupancy into a Tenancy query.
9. `can_manage` flag for lease buttons; status badge label casing; unit label uniqueness case-insensitive (`lower(label)`); test for shared `landlord` prop null case; Task 5 test gaps (sibling phone collision on update, email validation).

## Phase 3 (Ledger + Billing)
- Money: cap user amounts to ~12 naira digits (JS 2^53 and percentageBps overflow); `MoneyCast::set(null)` for nullable money columns; `toDecimalString(PHP_INT_MIN)`.
- Currency hardcoded NGN in LeaseRequest validation text, ₦ label, formatMoney 2-decimals assumption.
- Date/period sanity limits on leases (year bounds, period vs length).
- Upcoming lease shows vacant until sync runs (derive occupancy from dates?).
- Ending-soon list capped at 10 without truncation hint.
- Late-fee columns on leases (spec) land in Phase 3.

## Phase 7 (Admin)
- `audit_logs.landlord_id` nullOnDelete vs append-only semantics.

## Phase 8 (Production)
- DatabaseSeeder known-password landlord: guard to local/testing.
- Composite FKs for landlord_id consistency (`units (property_id, landlord_id)`, leases).
- Scheduler: `schedule:run` cron; `->onOneServer()` with multiple servers; sync swallows unique conflicts (report to Sentry).
- Sequential IDs: 403 vs 404 reveals existence; consider ULID route keys.

## Phase 7 (Admin) / accepted risks (from Phase 2b review)
- **Manager self-link via phone change:** a manager with `tenants.edit` can set an offline tenant's phone to their own, invite and accept, linking themselves to that tenant (read-only My homes). Audited (`tenant.updated`, `tenant.invited`, `tenant.linked`). Consider owner approval or an admin alert when the linked user manages that landlord.
- **Unique-phone oracle:** tenant phone uniqueness is landlord-wide, so a selected-scope manager with `tenants.create` learns a phone exists among tenants they cannot see (existence only).
- **Manager-issued tenant invite survives manager revocation:** stays valid until accepted/expired/cancelled by the owner. Consider revoking a manager's open tenant invites on revocation.

## Accepted risks and follow-ups (from Phase 2b final review)
- **Invite token-holder account-existence oracle:** anyone holding a valid invite link sees `guest_existing` vs `guest_new`, revealing whether the invited phone has an Ibudo account. Accepted: the holder already received the SMS for that phone.
- **Phone pre-claim via invite link:** someone with the link can register the invited phone before its owner (the OTP still goes to that phone, so verification fails without it). Accepted; revisit if OTP delivery changes.
- **Multi-tab landlord context drift:** a manager switching landlord in one tab makes other tabs act for the new landlord on their next request. **Fixed:** frontend sends `X-Landlord-Id` (page's landlord) on every non-GET Inertia visit; `ResolveCurrentLandlord` refuses mismatches with a redirect to dashboard plus error toast (not a bare 409, which Inertia shows as an error modal). Missing header is allowed (non-Inertia clients).
- **Dependent permissions at acceptance (Phase 7):** `ManagerInviteHandler` keeps `tenants.create` / `tenants.edit` / `leases.manage` even if `tenants.view` is missing from a tampered payload (policies now also require `tenants.view`, so no power leaks). Drop dependent permissions at acceptance.
- **Revoke a manager's open tenant invites on manager revocation (before Phase 4).**
- **Save + audit transactional (Phase 8):** most writes save then audit outside one transaction; a failed audit insert leaves an unaudited write.
- **Portfolio null-object `UnitOccupancy` (Phase 8):** Portfolio relies on Tenancy binding the contract; add a null-object default so Portfolio boots alone.
- **Unit-label dedupe pre-check before prod migrate (Phase 8):** the case-insensitive unique index fails on existing duplicates; add a pre-check/dedupe step.
- **SMS failure after invite write (Phase 6):** `InviteService` commits the invite then sends the SMS; a provider failure leaves an open invite nobody received (owner can resend). Queue with retry in Phase 6.

## Phase 2b final re-review (deferred)
- Phase 8: possible deadlock between TenantController::update (tenant lock then invite update) and AcceptInvite (invite lock then tenant lock); lock invite rows first or retry the transaction.
- Phase 8: skip computing `nav` on landlord-context pages (duplicate queries).
- Cosmetic: ManagerInviteHandler emptied-scope message when payload has no scope.
