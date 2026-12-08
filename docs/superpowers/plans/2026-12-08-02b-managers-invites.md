# Phase 2b: Managers, Invites, Tenant Linking Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A landlord can invite managers by SMS with property scope and per-permission toggles, managers act for one or more landlords through a switcher with strictly scoped visibility, and a landlord (or permitted manager) can invite an offline tenant to link their account and see their homes.

**Architecture:** `Portfolio` gains `ManagerAssignment` (+ pivot), an immutable per-request `AccessScope` built once by the scoped `LandlordAccess`, a shared `LandlordContext` resolver (owner lazy-create, manager session choice re-validated every request) used by both the `landlord.context` middleware and `DashboardController`, and `visibleTo(AccessScope)` query scopes on `Property`, `Unit`, `Tenant`, `Lease` applied to every list and lookup. `Identity` gains generic `invites` (hashed single-use tokens, SMS delivery, acceptance with verified-phone match, invite registration) and dispatches role-specific acceptance to `InviteHandler`s registered by `Portfolio` (manager) and `Tenancy` (tenant), so `Identity` never imports either module. The `Portfolio -> Tenancy` dependency is removed via a `UnitOccupancy` contract implemented in `Tenancy`. Manager writes and owner manager-management actions go through `AuditLogger`.

**Tech Stack:** Laravel 13, PHP 8.4, Postgres 17, Inertia 3 + React 19 + TypeScript, Wayfinder, shadcn/ui, spatie/laravel-permission, PHPUnit 12, Larastan level 7, Pint, vite-plus (oxlint/oxfmt).

Spec: `docs/superpowers/specs/2026-12-07-mvp-core-collections-design.md` (sections 4 Identity/Portfolio/access rules, 5.2, 5.3, 8, 11). Previous plan: `docs/superpowers/plans/2026-12-08-02a-portfolio-tenancy.md`. Deferred items: `docs/superpowers/plans/phase-2a-deferred.md` (all "Phase 2b design notes" items are covered here).

## Global Constraints

- Cross-landlord or out-of-scope access returns 403 (policy) or 404 (scoped lookup), never data; validation never runs before authorization.
- FormRequests authorize via the policy in `authorize()` (before validation) AND controllers call `Gate::authorize`.
- Managers: never lazy-create a Landlord; assignment re-checked every request; revocation immediate.
- Owner only, always: delete property/unit/tenant, payout/KYC (future), managing managers and their invites, fee plans (future).
- `LandlordPermission::PropertiesManage = 'properties.manage'` is off by default. With it: scope=all managers create properties and edit any property and add/rename units; scope=selected managers edit selected properties and add/rename units in them but cannot create properties. Without it: view-only on properties/units in scope.
- Manager tenant visibility: scope=all sees all tenants of the landlord; scope=selected sees tenants with ANY lease (past, current, upcoming) in a selected property PLUS tenants they created (`tenants.created_by_user_id`) that have no leases yet.
- Tenant create/edit/lease actions additionally require `tenants.view` / `tenants.create` / `tenants.edit` / `leases.manage`; a selected-scope manager creates leases only on units in selected properties.
- Every list query and record lookup for customer data uses `visibleTo(AccessScope)`; policies use `LandlordAccess::forUser()`.
- Invite tokens: only SHA-256 hash stored; 7-day expiry; single use; acceptance requires verified phone equal to invite phone.
- Invite tokens are 48 random alphanumeric characters (`Str::random(48)`); resend rotates the token on the same row (old token stops working).
- Invite registration creates the account with no role; only `AcceptInvite` grants the invited role (never landlord). Public registration still creates landlords.
- Only `manager` and `tenant` roles can be invited (`InviteService::create` and `AcceptInvite` both check `Role::isInvitable()`).
- Tenant invites are superseded per tenant record (any phone); correcting a tenant's phone revokes its open invites, and acceptance requires the tenant's current phone to equal the invite phone.
- `tenants.view` gates every tenant-facing manager power: granting `tenants.create`, `tenants.edit` or `leases.manage` requires `tenants.view`; lease creation needs `tenants.view` + `leases.manage`; occupant names on property pages need `tenants.view`.
- The shared `landlord` Inertia prop is sent only on routes carrying `landlord.context` and on `dashboard`, plus an always-on read-only `nav` prop for landlord/manager active roles.
- SMS only via SmsProvider; tests use FakeSmsProvider.
- Money/phone/business-date conventions from 2a unchanged: integer kobo + ISO currency via `Money`; phones E.164 via `PhoneNumber::normalize()` (default `NG`); "today" via `BusinessDate::today()` (`Africa/Lagos`).
- Landlord routes: `['web', 'auth', 'phone.verified', 'active.role:landlord,manager', 'landlord.context']` (`PortfolioServiceProvider::LANDLORD_MIDDLEWARE`).
- Manager chooser routes: `['web', 'auth', 'phone.verified', 'active.role:manager']`. Tenant routes: `['web', 'auth', 'phone.verified', 'active.role:tenant']`, never behind `landlord.context`, scoped strictly by `tenants.user_id`.
- Manager landlord choice lives in session key `LandlordContext::SESSION_KEY = 'manager_landlord_id'`.
- Audit actions use dotted names (`property.updated`, `manager.revoked`, ...) with `landlordId` set; manager writes recorded via `ManagerAudit`; owner manager-management and all tenant invite actions (owner or manager) via `AuditLogger` directly.
- Rate limits: `invites.show` and `invites.register` `throttle:30,1`; `invites.accept` `throttle:10,1`; `invites.register.store` `throttle:6,1`; `managers.store`, `manager-invites.resend`, `tenants.invite.store` `throttle:10,1`.
- Module rules: `Identity` must not import `Portfolio` or `Tenancy`; `Portfolio` must not import `Tenancy` (enforced by `tests/Feature/ModuleBoundaryTest.php`).
- New migrations: `2026_12_08_000006` .. `2026_12_08_000009`; never edit already-run migrations.
- Frontend: Wayfinder named-route imports from `@/routes/...`, kit components, native `<select>`, `<input type="date">`, `<input type="checkbox">`, `<input type="radio">`; no new npm dependencies; `Inertia::flash('toast', ...)` for feedback.
- Tests: PHPUnit 12 on Postgres. Before each commit: `composer lint && composer test`; when TS changed also `npm run check:fix && npm run build && npm run types:check`.

---

## File Structure

```
app/Modules/Portfolio/
  Contracts/UnitOccupancy.php                    occupancy without importing Tenancy
  Enums/LandlordPermission.php                   (modify) PropertiesManage, label(), assignable(), options()
  Enums/ManagerScope.php                         all | selected
  Models/ManagerAssignment.php                   assignment + properties pivot, toAccessScope()
  Models/{Property,Unit}.php                     (modify) scopeVisibleTo(); Unit loses lease relations
  Access/AccessScope.php                         immutable per-request access value
  Access/LandlordAccess.php                      (modify) forUser()/forUserOrFail()/allows(..., ?propertyId)/flush()
  Access/CurrentLandlord.php                     (modify) clear()
  Access/LandlordContext.php                     shared resolver (middleware + dashboard)
  Access/ManagerAudit.php                        audits manager writes
  Invites/ManagerInviteHandler.php               creates/updates assignment on acceptance
  Policies/{PropertyPolicy,UnitPolicy}.php       (modify) scope-aware
  Policies/ManagerAssignmentPolicy.php           owner only
  Http/Middleware/ResolveCurrentLandlord.php     (modify) uses LandlordContext
  Http/Controllers/{PropertyController,UnitController}.php   (modify)
  Http/Controllers/LandlordContextController.php chooser + switch
  Http/Controllers/{ManagerController,ManagerInviteController}.php
  Http/Requests/{ManagerAccessRequest,ManagerInviteRequest,ManagerAssignmentRequest}.php
  Http/Requests/UnitRequest.php                  (modify) case-insensitive label
  routes.php, routes-context.php, PortfolioServiceProvider.php
app/Modules/Tenancy/
  Queries/LeaseUnitOccupancy.php                 implements UnitOccupancy
  Queries/LandlordOverview.php                   (modify) for(AccessScope)
  Models/{Tenant,Lease}.php                      (modify) scopeVisibleTo(), Tenant::isVisibleTo()
  Enums/LeaseStatus.php                          (modify) label()
  Invites/TenantInviteHandler.php                links tenants.user_id on acceptance
  Policies/{TenantPolicy,LeasePolicy}.php        (modify) scope-aware, TenantPolicy::invite
  Http/Controllers/{TenantController,LeaseController}.php    (modify)
  Http/Controllers/{TenantInviteController,MyHomesController}.php
  routes.php, routes-tenant.php, TenancyServiceProvider.php
app/Modules/Identity/
  Enums/Role.php                                 (modify) label(), isInvitable()
  Enums/InviteStatus.php
  Models/Invite.php
  Contracts/InviteHandler.php
  Invites/{InviteHandlers,InviteService,AcceptInvite}.php
  Invites/{InviteUnavailableException,InvitePhoneMismatchException}.php
  Http/Controllers/{InviteController,InviteRegistrationController}.php
  routes.php, IdentityServiceProvider.php        (modify)
app/Http/Controllers/DashboardController.php      (modify) owner/manager/tenant branches
app/Http/Middleware/HandleInertiaRequests.php     (modify) landlord prop: role, permissions, accessible
database/migrations/2026_12_08_000006_make_unit_labels_case_insensitive.php
database/migrations/2026_12_08_000007_create_manager_assignments_tables.php
database/migrations/2026_12_08_000008_add_created_by_user_id_to_tenants_table.php
database/migrations/2026_12_08_000009_create_invites_table.php
database/factories/{ManagerAssignmentFactory,InviteFactory}.php
resources/js/types/{auth,portfolio,managers,index,global.d}.ts
resources/js/components/{manager-access-fields,landlord-switcher}.tsx
resources/js/components/{app-sidebar,user-menu-content}.tsx        (modify)
resources/js/pages/landlord/{choose,dashboard}.tsx
resources/js/pages/managers/{index,create,edit}.tsx
resources/js/pages/auth/{invite,invite-register}.tsx
resources/js/pages/tenant/homes.tsx
resources/js/pages/{properties,units,tenants}/*.tsx                 (modify) can props
tests/Concerns/CreatesManagers.php
tests/Fakes/{FakeSmsProvider,FakeInviteHandler}.php
tests/Feature/ModuleBoundaryTest.php
tests/Feature/Portfolio/{ManagerAccessTest,ManagerContextTest,ManagerPortfolioAccessTest,ManagerManagementTest,ManagerPagesTest}.php
tests/Feature/Tenancy/{ManagerTenancyAccessTest,TenantLinkingTest}.php
tests/Feature/Identity/{InviteServiceTest,InviteAcceptanceTest}.php
tests/Feature/RouteInventoryTest.php                                 (modify in Tasks 3, 10, 11)
```

---

### Task 1: Break the Portfolio -> Tenancy cycle and close small 2a deferred items

**Files:**
- Create: `app/Modules/Portfolio/Contracts/UnitOccupancy.php`, `app/Modules/Tenancy/Queries/LeaseUnitOccupancy.php`, `database/migrations/2026_12_08_000006_make_unit_labels_case_insensitive.php`, `tests/Feature/ModuleBoundaryTest.php`
- Modify: `app/Modules/Portfolio/Models/Unit.php`, `app/Modules/Portfolio/Http/Controllers/PropertyController.php`, `app/Modules/Portfolio/Http/Controllers/UnitController.php`, `app/Modules/Portfolio/Http/Requests/UnitRequest.php`, `app/Modules/Tenancy/TenancyServiceProvider.php`, `app/Modules/Tenancy/Http/Controllers/LeaseController.php`, `app/Modules/Tenancy/Http/Controllers/TenantController.php`, `app/Modules/Tenancy/Enums/LeaseStatus.php`, `resources/js/types/portfolio.ts`, `resources/js/pages/tenants/show.tsx`
- Test: `tests/Feature/ModuleBoundaryTest.php`, `tests/Feature/Portfolio/UnitTest.php`, `tests/Feature/Tenancy/TenantTest.php`, `tests/Feature/Tenancy/LeaseTest.php`, `tests/Feature/Portfolio/LandlordContextTest.php`

**Interfaces:**
- Consumes: `Lease`, `LeaseStatus::Active`, `Tenant`, `CurrentLandlord`.
- Produces:
  - `interface App\Modules\Portfolio\Contracts\UnitOccupancy { occupants(array<int,int> $unitIds): array<int,string>; hasLeaseHistory(int $unitId): bool; }` bound to `App\Modules\Tenancy\Queries\LeaseUnitOccupancy` in `TenancyServiceProvider::register()`
  - `Unit` no longer has `leases()` / `activeLease()`
  - `LeaseStatus::label(): string` (`Upcoming`, `Active`, `Ended`); tenants.show lease rows gain `status_label: string`
  - Unique index `units_property_id_lower_label_unique ON units (property_id, lower(label))` (old `units_property_id_label_unique` dropped); `UnitRequest` label uniqueness is case-insensitive with message `This property already has a unit with that label.`

- [ ] **Step 1: Write failing tests**

`tests/Feature/ModuleBoundaryTest.php`:

```php
<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Finder\SplFileInfo;
use Tests\TestCase;

class ModuleBoundaryTest extends TestCase
{
    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function boundaries(): array
    {
        return [
            'Portfolio does not import Tenancy' => ['Portfolio', ['App\\Modules\\Tenancy']],
            'Identity does not import Portfolio or Tenancy' => ['Identity', ['App\\Modules\\Portfolio', 'App\\Modules\\Tenancy']],
        ];
    }

    /**
     * @param  list<string>  $forbidden
     */
    #[DataProvider('boundaries')]
    public function test_module_does_not_import_forbidden_modules(string $module, array $forbidden): void
    {
        $offenders = collect(File::allFiles(app_path("Modules/{$module}")))
            ->filter(function (SplFileInfo $file) use ($forbidden): bool {
                $source = $file->getContents();

                foreach ($forbidden as $namespace) {
                    if (str_contains($source, $namespace)) {
                        return true;
                    }
                }

                return false;
            })
            ->map(fn (SplFileInfo $file) => $file->getRelativePathname())
            ->values()
            ->all();

        $this->assertSame([], $offenders);
    }
}
```

Append to `tests/Feature/Portfolio/UnitTest.php` (inside the class; add `use Illuminate\Database\QueryException;` to the imports):

```php
    public function test_unit_label_uniqueness_ignores_case(): void
    {
        $landlord = $this->createLandlord();
        $property = Property::factory()->for($landlord)->create();
        $unit = Unit::factory()->for($property)->create(['label' => 'Flat 1']);
        Unit::factory()->for($property)->create(['label' => 'Flat 2']);

        $this->actingAs($landlord->owner)->post(route('properties.units.store', $property), ['label' => 'FLAT 1'])
            ->assertSessionHasErrors(['label' => 'This property already has a unit with that label.']);
        $this->actingAs($landlord->owner)->put(route('units.update', $unit), ['label' => 'flat 2'])
            ->assertSessionHasErrors('label');
        $this->actingAs($landlord->owner)->put(route('units.update', $unit), ['label' => 'FLAT 1'])
            ->assertSessionHasNoErrors();
        $this->assertSame('FLAT 1', $unit->fresh()?->label);
    }

    public function test_database_rejects_case_insensitive_duplicate_labels(): void
    {
        $unit = Unit::factory()->create(['label' => 'Flat 1']);

        $this->expectException(QueryException::class);

        Unit::factory()->for($unit->property)->create(['label' => 'flat 1']);
    }
```

Append to `tests/Feature/Tenancy/TenantTest.php` (inside the class):

```php
    public function test_update_rejects_phone_of_sibling_tenant(): void
    {
        $landlord = $this->createLandlord();
        Tenant::factory()->for($landlord)->create(['phone' => '+2348031111111']);
        $tenant = Tenant::factory()->for($landlord)->create(['phone' => '+2348032222222']);

        $this->actingAs($landlord->owner)->put(route('tenants.update', $tenant), [
            'name' => $tenant->name,
            'phone' => '0803 111 1111',
        ])->assertSessionHasErrors('phone');

        $this->assertSame('+2348032222222', $tenant->fresh()?->phone);
    }

    public function test_invalid_email_is_rejected(): void
    {
        $landlord = $this->createLandlord();

        $this->actingAs($landlord->owner)->post(route('tenants.store'), [
            'name' => 'Chinedu', 'phone' => '0803 123 4567', 'email' => 'not-an-email',
        ])->assertSessionHasErrors('email');

        $this->assertDatabaseCount('tenants', 0);
    }
```

In `tests/Feature/Tenancy/LeaseTest.php`, in `test_property_page_shows_occupancy_and_tenant_page_shows_leases`, replace:

```php
                ->where('leases.0.status', 'active')
```

with:

```php
                ->where('leases.0.status', 'active')
                ->where('leases.0.status_label', 'Active')
```

Append to `tests/Feature/Portfolio/LandlordContextTest.php` (inside the class; add `use Inertia\Testing\AssertableInertia;` to the imports):

```php
    public function test_shared_landlord_prop_is_null_outside_landlord_routes(): void
    {
        $landlord = $this->createLandlord();

        $this->actingAs($landlord->owner)->get(route('profile.edit'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('landlord', null));
    }
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test tests/Feature/ModuleBoundaryTest.php tests/Feature/Portfolio/UnitTest.php tests/Feature/Tenancy/TenantTest.php tests/Feature/Tenancy/LeaseTest.php tests/Feature/Portfolio/LandlordContextTest.php`
Expected: FAIL: `Portfolio does not import Tenancy` lists `Models/Unit.php`; `test_unit_label_uniqueness_ignores_case` (no error for `FLAT 1`); `test_database_rejects_case_insensitive_duplicate_labels` (no exception); `leases.0.status_label` missing. `test_update_rejects_phone_of_sibling_tenant`, `test_invalid_email_is_rejected` and `test_shared_landlord_prop_is_null_outside_landlord_routes` already pass (characterization tests for deferred gaps).

- [ ] **Step 3: Implement the occupancy contract and remove lease relations from Unit**

`app/Modules/Portfolio/Contracts/UnitOccupancy.php`:

```php
<?php

namespace App\Modules\Portfolio\Contracts;

/**
 * Lease facts Portfolio needs without depending on the Tenancy module.
 * The Tenancy module binds the implementation (LeaseUnitOccupancy).
 */
interface UnitOccupancy
{
    /**
     * Current occupant name for each occupied unit among $unitIds.
     *
     * @param  array<int, int>  $unitIds
     * @return array<int, string> unit id => tenant name
     */
    public function occupants(array $unitIds): array;

    public function hasLeaseHistory(int $unitId): bool;
}
```

`app/Modules/Tenancy/Queries/LeaseUnitOccupancy.php`:

```php
<?php

namespace App\Modules\Tenancy\Queries;

use App\Modules\Portfolio\Contracts\UnitOccupancy;
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Models\Lease;

final class LeaseUnitOccupancy implements UnitOccupancy
{
    public function occupants(array $unitIds): array
    {
        if ($unitIds === []) {
            return [];
        }

        $occupants = [];

        Lease::query()
            ->join('tenants', 'tenants.id', '=', 'leases.tenant_id')
            ->whereIn('leases.unit_id', array_values($unitIds))
            ->where('leases.status', LeaseStatus::Active->value)
            ->get(['leases.unit_id', 'tenants.name as tenant_name'])
            ->each(function (Lease $row) use (&$occupants): void {
                $occupants[(int) $row->unit_id] = (string) $row->getAttribute('tenant_name');
            });

        return $occupants;
    }

    public function hasLeaseHistory(int $unitId): bool
    {
        return Lease::query()->where('unit_id', $unitId)->exists();
    }
}
```

In `app/Modules/Tenancy/TenancyServiceProvider.php` add the import `use App\Modules\Portfolio\Contracts\UnitOccupancy;` and `use App\Modules\Tenancy\Queries\LeaseUnitOccupancy;`, and add this method above `boot()`:

```php
    public function register(): void
    {
        $this->app->bind(UnitOccupancy::class, LeaseUnitOccupancy::class);
    }
```

Replace `app/Modules/Portfolio/Models/Unit.php` with:

```php
<?php

namespace App\Modules\Portfolio\Models;

use Database\Factories\UnitFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $landlord_id
 * @property int $property_id
 * @property string $label
 * @property-read Property $property
 */
class Unit extends Model
{
    /** @use HasFactory<UnitFactory> */
    use HasFactory;

    protected $fillable = ['label'];

    protected static function newFactory(): UnitFactory
    {
        return UnitFactory::new();
    }

    /**
     * @return BelongsTo<Property, $this>
     */
    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }
}
```

In `app/Modules/Portfolio/Http/Controllers/PropertyController.php` add `use App\Modules\Portfolio\Contracts\UnitOccupancy;` and replace:

```php
    public function __construct(private readonly CurrentLandlord $current) {}
```

with:

```php
    public function __construct(
        private readonly CurrentLandlord $current,
        private readonly UnitOccupancy $occupancy,
    ) {}
```

Replace the body of `show()`:

```php
        Gate::authorize('view', $property);

        return Inertia::render('properties/show', [
            'property' => $this->detail($property),
            'units' => $property->units()->with('activeLease.tenant')->orderBy('label')->get()->map(fn (Unit $unit) => $this->unitRow($unit)),
        ]);
```

with:

```php
        Gate::authorize('view', $property);

        $units = $property->units()->orderBy('label')->get();
        $occupants = $this->occupancy->occupants($units->map(fn (Unit $unit) => $unit->id)->all());

        return Inertia::render('properties/show', [
            'property' => $this->detail($property),
            'units' => $units->map(fn (Unit $unit) => $this->unitRow($unit, $occupants)),
        ]);
```

Replace the `unitRow()` method with:

```php
    /**
     * @param  array<int, string>  $occupants
     * @return array{id: int, label: string, occupied: bool, tenant_name: string|null}
     */
    private function unitRow(Unit $unit, array $occupants): array
    {
        return [
            'id' => $unit->id,
            'label' => $unit->label,
            'occupied' => array_key_exists($unit->id, $occupants),
            'tenant_name' => $occupants[$unit->id] ?? null,
        ];
    }
```

In `app/Modules/Portfolio/Http/Controllers/UnitController.php` add `use App\Modules\Portfolio\Contracts\UnitOccupancy;`, add as the first member of the class:

```php
    public function __construct(private readonly UnitOccupancy $occupancy) {}
```

and in `destroy()` replace:

```php
        if ($unit->leases()->exists()) {
```

with:

```php
        if ($this->occupancy->hasLeaseHistory($unit->id)) {
```

In `app/Modules/Tenancy/Http/Controllers/LeaseController.php` add `use App\Modules\Portfolio\Contracts\UnitOccupancy;`, change the signature `public function create(Request $request): Response` to `public function create(Request $request, UnitOccupancy $occupancy): Response`, and replace:

```php
        $units = Unit::query()
            ->where('landlord_id', $landlordId)
            ->with(['property', 'activeLease'])
            ->get()
            ->sortBy(fn (Unit $unit) => $unit->property->name.' '.$unit->label)
            ->values()
            ->map(fn (Unit $unit) => [
                'id' => $unit->id,
                'label' => $unit->property->name.' · '.$unit->label,
                'occupied' => $unit->activeLease !== null,
            ]);
```

with:

```php
        $unitModels = Unit::query()
            ->where('landlord_id', $landlordId)
            ->with('property')
            ->get()
            ->sortBy(fn (Unit $unit) => $unit->property->name.' '.$unit->label)
            ->values();
        $occupants = $occupancy->occupants($unitModels->map(fn (Unit $unit) => $unit->id)->all());
        $units = $unitModels->map(fn (Unit $unit) => [
            'id' => $unit->id,
            'label' => $unit->property->name.' · '.$unit->label,
            'occupied' => array_key_exists($unit->id, $occupants),
        ]);
```

- [ ] **Step 4: Status label, case-insensitive unit labels**

In `app/Modules/Tenancy/Enums/LeaseStatus.php` add after the cases:

```php
    public function label(): string
    {
        return match ($this) {
            self::Upcoming => 'Upcoming',
            self::Active => 'Active',
            self::Ended => 'Ended',
        };
    }
```

In `app/Modules/Tenancy/Http/Controllers/TenantController.php` `show()`, replace:

```php
                    'status' => $lease->status->value,
```

with:

```php
                    'status' => $lease->status->value,
                    'status_label' => $lease->status->label(),
```

`database/migrations/2026_12_08_000006_make_unit_labels_case_insensitive.php`:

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
        Schema::table('units', fn (Blueprint $table) => $table->dropUnique(['property_id', 'label']));

        DB::statement('CREATE UNIQUE INDEX units_property_id_lower_label_unique ON units (property_id, lower(label))');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS units_property_id_lower_label_unique');

        Schema::table('units', fn (Blueprint $table) => $table->unique(['property_id', 'label']));
    }
};
```

Replace `app/Modules/Portfolio/Http/Requests/UnitRequest.php` with:

```php
<?php

namespace App\Modules\Portfolio\Http\Requests;

use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class UnitRequest extends FormRequest
{
    public function authorize(): bool
    {
        $unit = $this->route('unit');
        if ($unit instanceof Unit) {
            return Gate::allows('update', $unit);
        }

        $property = $this->route('property');

        return $property instanceof Property && Gate::allows('update', $property);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $unit = $this->route('unit');
        $property = $this->route('property');
        $propertyId = $unit instanceof Unit ? $unit->property_id : ($property instanceof Property ? $property->id : 0);
        $ignoreId = $unit instanceof Unit ? $unit->id : null;

        return [
            'label' => [
                'required', 'string', 'max:60',
                function (string $attribute, mixed $value, Closure $fail) use ($propertyId, $ignoreId): void {
                    $taken = Unit::query()
                        ->where('property_id', $propertyId)
                        ->whereRaw('lower(label) = lower(?)', [(string) $value])
                        ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
                        ->exists();

                    if ($taken) {
                        $fail('This property already has a unit with that label.');
                    }
                },
            ],
        ];
    }
}
```

In `resources/js/types/portfolio.ts`, in `LeaseRow` replace:

```ts
    status: 'upcoming' | 'active' | 'ended';
```

with:

```ts
    status: 'upcoming' | 'active' | 'ended';
    status_label: string;
```

In `resources/js/pages/tenants/show.tsx` replace:

```tsx
                                                {lease.status}
```

with:

```tsx
                                                {lease.status_label}
```

- [ ] **Step 5: Run tests to verify they pass**

Run: `php artisan test`
Expected: PASS (all tests, including the property page occupancy assertions in `LeaseTest`).

- [ ] **Step 6: Commit**

```bash
composer lint && composer test
npm run check:fix && npm run build && npm run types:check
git add -A
git commit -m "refactor: break Portfolio->Tenancy cycle; case-insensitive unit labels; lease status labels"
```

---

### Task 2: Manager assignments, AccessScope and visibility scopes

**Files:**
- Create: `database/migrations/2026_12_08_000007_create_manager_assignments_tables.php`, `database/migrations/2026_12_08_000008_add_created_by_user_id_to_tenants_table.php`, `app/Modules/Portfolio/Enums/ManagerScope.php`, `app/Modules/Portfolio/Models/ManagerAssignment.php`, `database/factories/ManagerAssignmentFactory.php`, `app/Modules/Portfolio/Access/AccessScope.php`, `tests/Concerns/CreatesManagers.php`
- Modify: `app/Modules/Portfolio/Enums/LandlordPermission.php`, `app/Modules/Portfolio/Access/LandlordAccess.php`, `app/Modules/Portfolio/Access/CurrentLandlord.php`, `app/Modules/Portfolio/Models/Property.php`, `app/Modules/Portfolio/Models/Unit.php`, `app/Modules/Tenancy/Models/Tenant.php`, `app/Modules/Tenancy/Models/Lease.php`
- Test: `tests/Feature/Portfolio/ManagerAccessTest.php`

**Interfaces:**
- Consumes: `CurrentLandlord`, `Role::Manager`, `UnitFactory`, `LeaseFactory`, `TenantFactory`.
- Produces:
  - `LandlordPermission::PropertiesManage = 'properties.manage'`, `label(): string`, `static assignable(): list<LandlordPermission>` (`PropertiesManage, TenantsView, TenantsCreate, TenantsEdit, LeasesManage`), `static options(): list<array{value: string, label: string}>` (assignable only)
  - `ManagerScope` cases `All = 'all'`, `Selected = 'selected'`, `label()`, `static options()`
  - `ManagerAssignment` (`id`, `manager_user_id`, `landlord_id`, `scope: ManagerScope`, `permissions: list<string>`, `revoked_at`), relations `manager()`, `landlord()`, `properties()` (pivot `manager_assignment_property`), scope `active()`, `permissionList(): list<LandlordPermission>`, `toAccessScope(): AccessScope`
  - DB: partial unique index `manager_assignments_one_active (manager_user_id, landlord_id) WHERE revoked_at IS NULL`; `tenants.created_by_user_id` nullable FK; partial unique index `tenants_one_record_per_user_per_landlord (landlord_id, user_id) WHERE user_id IS NOT NULL`
  - `final readonly class AccessScope(int $landlordId, int $userId, bool $owner, bool $allProperties, list<int> $propertyIds, list<LandlordPermission> $permissions)` with `static forOwner(int $landlordId, int $userId)`, `coversAllProperties()`, `covers(int $propertyId)`, `includes(int $landlordId, int $propertyId)`, `grants(LandlordPermission)`, `canCreateProperties()`, `canManageProperty(int $landlordId, int $propertyId)`, `permissionValues(): list<string>`
  - `LandlordAccess::forUser(User): ?AccessScope` (current landlord, cached per user+landlord until `flush()`), `forUserOrFail(User): AccessScope` (throws `AuthorizationException`), `allows(User, int $landlordId, LandlordPermission, ?int $propertyId = null): bool`, `isOwner(User, int $landlordId): bool` (unchanged), `flush(): void`
  - `CurrentLandlord::clear(): void`
  - Query scopes `Property::visibleTo(AccessScope)`, `Unit::visibleTo(AccessScope)`, `Lease::visibleTo(AccessScope)`, `Tenant::visibleTo(AccessScope)`; `Tenant::isVisibleTo(AccessScope): bool`
  - Test trait `Tests\Concerns\CreatesManagers::createManager(Landlord $landlord, ManagerScope $scope = ManagerScope::All, list<LandlordPermission> $permissions = [], list<Property> $properties = [], ?User $user = null): ManagerAssignment` (user gets role manager, active role manager)

- [ ] **Step 1: Write failing tests**

`tests/Concerns/CreatesManagers.php`:

```php
<?php

namespace Tests\Concerns;

use App\Models\User;
use App\Modules\Identity\Enums\Role;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\ManagerScope;
use App\Modules\Portfolio\Models\Landlord;
use App\Modules\Portfolio\Models\ManagerAssignment;
use App\Modules\Portfolio\Models\Property;

trait CreatesManagers
{
    /**
     * @param  list<LandlordPermission>  $permissions
     * @param  list<Property>  $properties
     */
    protected function createManager(
        Landlord $landlord,
        ManagerScope $scope = ManagerScope::All,
        array $permissions = [],
        array $properties = [],
        ?User $user = null,
    ): ManagerAssignment {
        $user ??= User::factory()->create();

        if (! $user->hasRole(Role::Manager->value)) {
            $user->assignRole(Role::Manager->value);
        }
        $user->switchRole(Role::Manager);

        $assignment = ManagerAssignment::factory()->for($landlord)->create([
            'manager_user_id' => $user->id,
            'scope' => $scope,
            'permissions' => array_map(fn (LandlordPermission $permission) => $permission->value, $permissions),
        ]);
        $assignment->properties()->sync(array_map(fn (Property $property) => $property->id, $properties));

        return $assignment->load('manager');
    }
}
```

`tests/Feature/Portfolio/ManagerAccessTest.php`:

```php
<?php

namespace Tests\Feature\Portfolio;

use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\ManagerScope;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesLandlords;
use Tests\Concerns\CreatesManagers;
use Tests\TestCase;

class ManagerAccessTest extends TestCase
{
    use CreatesLandlords, CreatesManagers, RefreshDatabase;

    public function test_owner_scope_grants_every_permission_on_all_properties(): void
    {
        $landlord = $this->createLandlord();
        app(CurrentLandlord::class)->set($landlord);

        $scope = app(LandlordAccess::class)->forUserOrFail($landlord->owner);

        $this->assertTrue($scope->owner);
        $this->assertSame($landlord->id, $scope->landlordId);
        $this->assertTrue($scope->coversAllProperties());
        $this->assertTrue($scope->canCreateProperties());
        foreach (LandlordPermission::cases() as $permission) {
            $this->assertTrue($scope->grants($permission));
        }
    }

    public function test_selected_manager_scope_reflects_the_assignment(): void
    {
        $landlord = $this->createLandlord();
        $a = Property::factory()->for($landlord)->create();
        $b = Property::factory()->for($landlord)->create();
        $assignment = $this->createManager(
            $landlord,
            ManagerScope::Selected,
            [LandlordPermission::TenantsView, LandlordPermission::PropertiesManage],
            [$a],
        );
        app(CurrentLandlord::class)->set($landlord);
        $access = app(LandlordAccess::class);

        $scope = $access->forUserOrFail($assignment->manager);

        $this->assertFalse($scope->owner);
        $this->assertSame([$a->id], $scope->propertyIds);
        $this->assertTrue($scope->covers($a->id));
        $this->assertFalse($scope->covers($b->id));
        $this->assertTrue($scope->grants(LandlordPermission::TenantsView));
        $this->assertFalse($scope->grants(LandlordPermission::LeasesManage));
        $this->assertFalse($scope->canCreateProperties());
        $this->assertTrue($scope->canManageProperty($landlord->id, $a->id));
        $this->assertFalse($scope->canManageProperty($landlord->id, $b->id));
        $this->assertSame(['tenants.view', 'properties.manage'], $scope->permissionValues());
        $this->assertTrue($access->allows($assignment->manager, $landlord->id, LandlordPermission::TenantsView, $a->id));
        $this->assertFalse($access->allows($assignment->manager, $landlord->id, LandlordPermission::TenantsView, $b->id));
        $this->assertFalse($access->isOwner($assignment->manager, $landlord->id));
    }

    public function test_all_scope_manager_with_properties_manage_can_create_properties(): void
    {
        $landlord = $this->createLandlord();
        $assignment = $this->createManager($landlord, ManagerScope::All, [LandlordPermission::PropertiesManage]);
        app(CurrentLandlord::class)->set($landlord);

        $scope = app(LandlordAccess::class)->forUserOrFail($assignment->manager);

        $this->assertTrue($scope->coversAllProperties());
        $this->assertTrue($scope->canCreateProperties());
        $this->assertFalse($scope->grants(LandlordPermission::TenantsView));
    }

    public function test_revoked_and_foreign_assignments_grant_nothing(): void
    {
        $landlord = $this->createLandlord();
        $other = $this->createLandlord();
        $revoked = $this->createManager($landlord);
        $revoked->forceFill(['revoked_at' => now()])->save();
        $foreign = $this->createManager($other);
        app(CurrentLandlord::class)->set($landlord);
        $access = app(LandlordAccess::class);

        $this->assertNull($access->forUser($revoked->manager));
        $this->assertNull($access->forUser($foreign->manager));
        $this->assertFalse($access->allows($foreign->manager, $landlord->id, LandlordPermission::TenantsView));

        $this->expectException(AuthorizationException::class);
        $access->forUserOrFail($foreign->manager);
    }

    public function test_scope_is_cached_until_flushed(): void
    {
        $landlord = $this->createLandlord();
        $assignment = $this->createManager($landlord);
        app(CurrentLandlord::class)->set($landlord);
        $access = app(LandlordAccess::class);

        $this->assertNotNull($access->forUser($assignment->manager));
        $assignment->forceFill(['revoked_at' => now()])->save();
        $this->assertNotNull($access->forUser($assignment->manager));

        $access->flush();
        $this->assertNull($access->forUser($assignment->manager));
    }

    public function test_only_one_active_assignment_per_manager_and_landlord(): void
    {
        $landlord = $this->createLandlord();
        $assignment = $this->createManager($landlord);

        $assignment->forceFill(['revoked_at' => now()])->save();
        $this->createManager($landlord, user: $assignment->manager);

        $this->expectException(QueryException::class);
        $this->createManager($landlord, user: $assignment->manager);
    }

    public function test_visibility_scopes_for_selected_manager(): void
    {
        $landlord = $this->createLandlord();
        $a = Property::factory()->for($landlord)->create();
        $b = Property::factory()->for($landlord)->create();
        $unitA = Unit::factory()->for($a)->create();
        $unitB = Unit::factory()->for($b)->create();
        $manager = $this->createManager($landlord, ManagerScope::Selected, [LandlordPermission::TenantsView], [$a])->manager;

        $pastInA = Tenant::factory()->for($landlord)->create();
        $leaseA = Lease::factory()->for($unitA)->for($pastInA)->create([
            'starts_on' => '2025-01-01', 'ends_on' => '2025-12-31', 'status' => LeaseStatus::Ended,
        ]);
        $inB = Tenant::factory()->for($landlord)->create();
        Lease::factory()->for($unitB)->for($inB)->create();
        $mineWithoutLease = Tenant::factory()->for($landlord)->create(['created_by_user_id' => $manager->id]);
        Tenant::factory()->for($landlord)->create();
        $mineLeasedInB = Tenant::factory()->for($landlord)->create(['created_by_user_id' => $manager->id]);
        Lease::factory()->for($unitB)->for($mineLeasedInB)->create([
            'starts_on' => '2028-01-01', 'ends_on' => '2028-12-31', 'status' => LeaseStatus::Upcoming,
        ]);
        Property::factory()->create();

        app(CurrentLandlord::class)->set($landlord);
        $scope = app(LandlordAccess::class)->forUserOrFail($manager);

        $this->assertSame([$a->id], Property::query()->visibleTo($scope)->pluck('id')->all());
        $this->assertSame([$unitA->id], Unit::query()->visibleTo($scope)->pluck('id')->all());
        $this->assertSame([$leaseA->id], Lease::query()->visibleTo($scope)->pluck('id')->all());
        $this->assertEqualsCanonicalizing(
            [$pastInA->id, $mineWithoutLease->id],
            Tenant::query()->visibleTo($scope)->pluck('id')->all(),
        );
        $this->assertTrue($pastInA->isVisibleTo($scope));
        $this->assertFalse($inB->isVisibleTo($scope));
        $this->assertFalse($mineLeasedInB->isVisibleTo($scope));
    }

    public function test_all_scope_manager_sees_the_whole_landlord_and_nothing_else(): void
    {
        $landlord = $this->createLandlord();
        Property::factory()->for($landlord)->count(2)->create();
        Tenant::factory()->for($landlord)->count(3)->create();
        Property::factory()->create();
        Tenant::factory()->create();
        $manager = $this->createManager($landlord)->manager;

        app(CurrentLandlord::class)->set($landlord);
        $scope = app(LandlordAccess::class)->forUserOrFail($manager);

        $this->assertSame(2, Property::query()->visibleTo($scope)->count());
        $this->assertSame(3, Tenant::query()->visibleTo($scope)->count());
    }
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test tests/Feature/Portfolio/ManagerAccessTest.php`
Expected: FAIL with `Class "App\Modules\Portfolio\Models\ManagerAssignment" not found` (and `ManagerScope` not found).

- [ ] **Step 3: Migrations**

`database/migrations/2026_12_08_000007_create_manager_assignments_tables.php`:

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
        Schema::create('manager_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('manager_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('landlord_id')->constrained()->restrictOnDelete();
            $table->string('scope', 20);
            $table->jsonb('permissions')->default('[]');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index('landlord_id');
            $table->index('manager_user_id');
        });

        DB::statement('CREATE UNIQUE INDEX manager_assignments_one_active ON manager_assignments (manager_user_id, landlord_id) WHERE revoked_at IS NULL');
        DB::statement("ALTER TABLE manager_assignments ADD CONSTRAINT manager_assignments_scope_check CHECK (scope IN ('all', 'selected'))");

        Schema::create('manager_assignment_property', function (Blueprint $table) {
            $table->foreignId('manager_assignment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('property_id')->constrained()->cascadeOnDelete();

            $table->primary(['manager_assignment_id', 'property_id']);
            $table->index('property_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('manager_assignment_property');
        Schema::dropIfExists('manager_assignments');
    }
};
```

`database/migrations/2026_12_08_000008_add_created_by_user_id_to_tenants_table.php`:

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
        Schema::table('tenants', function (Blueprint $table) {
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->index('created_by_user_id');
        });

        DB::statement('CREATE UNIQUE INDEX tenants_one_record_per_user_per_landlord ON tenants (landlord_id, user_id) WHERE user_id IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS tenants_one_record_per_user_per_landlord');

        Schema::table('tenants', function (Blueprint $table) {
            $table->dropForeign(['created_by_user_id']);
            $table->dropIndex(['created_by_user_id']);
            $table->dropColumn('created_by_user_id');
        });
    }
};
```

- [ ] **Step 4: Enums, model, factory**

Replace `app/Modules/Portfolio/Enums/LandlordPermission.php` with:

```php
<?php

namespace App\Modules\Portfolio\Enums;

enum LandlordPermission: string
{
    case TenantsView = 'tenants.view';
    case TenantsCreate = 'tenants.create';
    case TenantsEdit = 'tenants.edit';
    case LeasesManage = 'leases.manage';
    case ChargesManage = 'charges.manage';
    case PaymentsView = 'payments.view';
    case PaymentsRecordOffline = 'payments.record_offline';
    case ReportsView = 'reports.view';
    case PropertiesManage = 'properties.manage';

    public function label(): string
    {
        return match ($this) {
            self::TenantsView => 'View tenants',
            self::TenantsCreate => 'Add tenants',
            self::TenantsEdit => 'Edit tenants and invite them to Ibudo',
            self::LeasesManage => 'Create and end leases',
            self::ChargesManage => 'Manage charges',
            self::PaymentsView => 'View payments',
            self::PaymentsRecordOffline => 'Record offline payments',
            self::ReportsView => 'View reports',
            self::PropertiesManage => 'Edit properties and units',
        };
    }

    /**
     * Permissions an owner can grant to a manager today. The rest arrive with later phases.
     *
     * @return list<self>
     */
    public static function assignable(): array
    {
        return [self::PropertiesManage, self::TenantsView, self::TenantsCreate, self::TenantsEdit, self::LeasesManage];
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $permission) => ['value' => $permission->value, 'label' => $permission->label()], self::assignable());
    }
}
```

`app/Modules/Portfolio/Enums/ManagerScope.php`:

```php
<?php

namespace App\Modules\Portfolio\Enums;

enum ManagerScope: string
{
    case All = 'all';
    case Selected = 'selected';

    public function label(): string
    {
        return match ($this) {
            self::All => 'All properties',
            self::Selected => 'Selected properties',
        };
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $scope) => ['value' => $scope->value, 'label' => $scope->label()], self::cases());
    }
}
```

`app/Modules/Portfolio/Models/ManagerAssignment.php`:

```php
<?php

namespace App\Modules\Portfolio\Models;

use App\Models\User;
use App\Modules\Portfolio\Access\AccessScope;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\ManagerScope;
use Carbon\CarbonImmutable;
use Database\Factories\ManagerAssignmentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * @property int $id
 * @property int $manager_user_id
 * @property int $landlord_id
 * @property ManagerScope $scope
 * @property list<string> $permissions
 * @property CarbonImmutable|null $revoked_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read User $manager
 * @property-read Landlord $landlord
 * @property-read Collection<int, Property> $properties
 */
class ManagerAssignment extends Model
{
    /** @use HasFactory<ManagerAssignmentFactory> */
    use HasFactory;

    protected $fillable = ['scope', 'permissions'];

    protected function casts(): array
    {
        return [
            'scope' => ManagerScope::class,
            'permissions' => 'array',
            'revoked_at' => 'datetime',
        ];
    }

    protected static function newFactory(): ManagerAssignmentFactory
    {
        return ManagerAssignmentFactory::new();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_user_id');
    }

    /**
     * @return BelongsTo<Landlord, $this>
     */
    public function landlord(): BelongsTo
    {
        return $this->belongsTo(Landlord::class);
    }

    /**
     * @return BelongsToMany<Property, $this>
     */
    public function properties(): BelongsToMany
    {
        return $this->belongsToMany(Property::class, 'manager_assignment_property');
    }

    /**
     * @param  Builder<ManagerAssignment>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('manager_assignments.revoked_at');
    }

    /**
     * @return list<LandlordPermission>
     */
    public function permissionList(): array
    {
        return array_values(array_filter(array_map(
            fn (string $value) => LandlordPermission::tryFrom($value),
            $this->permissions,
        )));
    }

    public function toAccessScope(): AccessScope
    {
        return new AccessScope(
            landlordId: $this->landlord_id,
            userId: $this->manager_user_id,
            owner: false,
            allProperties: $this->scope === ManagerScope::All,
            propertyIds: $this->properties->map(fn (Property $property) => $property->id)->sort()->values()->all(),
            permissions: $this->permissionList(),
        );
    }
}
```

`database/factories/ManagerAssignmentFactory.php`:

```php
<?php

namespace Database\Factories;

use App\Models\User;
use App\Modules\Portfolio\Enums\ManagerScope;
use App\Modules\Portfolio\Models\Landlord;
use App\Modules\Portfolio\Models\ManagerAssignment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ManagerAssignment>
 */
class ManagerAssignmentFactory extends Factory
{
    protected $model = ManagerAssignment::class;

    public function definition(): array
    {
        return [
            'manager_user_id' => User::factory(),
            'landlord_id' => Landlord::factory(),
            'scope' => ManagerScope::All,
            'permissions' => [],
            'revoked_at' => null,
        ];
    }
}
```

- [ ] **Step 5: AccessScope and LandlordAccess**

`app/Modules/Portfolio/Access/AccessScope.php`:

```php
<?php

namespace App\Modules\Portfolio\Access;

use App\Modules\Portfolio\Enums\LandlordPermission;

/**
 * What one user may see and do for one landlord during the current request.
 */
final readonly class AccessScope
{
    /**
     * @param  list<int>  $propertyIds  Selected properties; ignored when the scope covers all properties.
     * @param  list<LandlordPermission>  $permissions
     */
    public function __construct(
        public int $landlordId,
        public int $userId,
        public bool $owner,
        public bool $allProperties,
        public array $propertyIds,
        public array $permissions,
    ) {}

    public static function forOwner(int $landlordId, int $userId): self
    {
        return new self($landlordId, $userId, true, true, [], LandlordPermission::cases());
    }

    public function coversAllProperties(): bool
    {
        return $this->owner || $this->allProperties;
    }

    public function covers(int $propertyId): bool
    {
        return $this->coversAllProperties() || in_array($propertyId, $this->propertyIds, true);
    }

    public function includes(int $landlordId, int $propertyId): bool
    {
        return $landlordId === $this->landlordId && $this->covers($propertyId);
    }

    public function grants(LandlordPermission $permission): bool
    {
        return $this->owner || in_array($permission, $this->permissions, true);
    }

    public function canCreateProperties(): bool
    {
        return $this->owner || ($this->allProperties && $this->grants(LandlordPermission::PropertiesManage));
    }

    public function canManageProperty(int $landlordId, int $propertyId): bool
    {
        return $this->includes($landlordId, $propertyId) && $this->grants(LandlordPermission::PropertiesManage);
    }

    /**
     * @return list<string>
     */
    public function permissionValues(): array
    {
        return array_map(fn (LandlordPermission $permission) => $permission->value, $this->permissions);
    }
}
```

Replace `app/Modules/Portfolio/Access/LandlordAccess.php` with:

```php
<?php

namespace App\Modules\Portfolio\Access;

use App\Models\User;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Models\ManagerAssignment;
use Illuminate\Auth\Access\AuthorizationException;

final class LandlordAccess
{
    /** @var array<string, AccessScope|null> */
    private array $scopes = [];

    public function __construct(private readonly CurrentLandlord $current) {}

    /**
     * The user owns the landlord account that is the current context and $landlordId is that account.
     */
    public function isOwner(User $user, int $landlordId): bool
    {
        return $this->current->isResolved()
            && $this->current->id() === $landlordId
            && $this->current->get()->owner_user_id === $user->id;
    }

    /**
     * The user's access to the current landlord, loaded once per request (owner or active manager assignment).
     */
    public function forUser(User $user): ?AccessScope
    {
        $landlordId = $this->current->id();

        if ($landlordId === null) {
            return null;
        }

        $key = $user->id.':'.$landlordId;

        if (! array_key_exists($key, $this->scopes)) {
            $this->scopes[$key] = $this->load($user, $landlordId);
        }

        return $this->scopes[$key];
    }

    /**
     * @throws AuthorizationException
     */
    public function forUserOrFail(User $user): AccessScope
    {
        return $this->forUser($user) ?? throw new AuthorizationException;
    }

    public function allows(User $user, int $landlordId, LandlordPermission $permission, ?int $propertyId = null): bool
    {
        $scope = $this->forUser($user);

        return $scope !== null
            && $scope->landlordId === $landlordId
            && $scope->grants($permission)
            && ($propertyId === null || $scope->covers($propertyId));
    }

    public function flush(): void
    {
        $this->scopes = [];
    }

    private function load(User $user, int $landlordId): ?AccessScope
    {
        if ($this->isOwner($user, $landlordId)) {
            return AccessScope::forOwner($landlordId, $user->id);
        }

        $assignment = ManagerAssignment::query()
            ->active()
            ->where('manager_user_id', $user->id)
            ->where('landlord_id', $landlordId)
            ->with('properties:id')
            ->first();

        return $assignment?->toAccessScope();
    }
}
```

In `app/Modules/Portfolio/Access/CurrentLandlord.php` add after `set()`:

```php
    public function clear(): void
    {
        $this->landlord = null;
    }
```

- [ ] **Step 6: Visibility scopes**

Replace `app/Modules/Portfolio/Models/Property.php` with:

```php
<?php

namespace App\Modules\Portfolio\Models;

use App\Modules\Portfolio\Access\AccessScope;
use App\Modules\Portfolio\Enums\PropertyType;
use Database\Factories\PropertyFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $landlord_id
 * @property string $name
 * @property string $address
 * @property PropertyType $type
 * @property int|null $units_count
 */
class Property extends Model
{
    /** @use HasFactory<PropertyFactory> */
    use HasFactory;

    protected $fillable = ['name', 'address', 'type'];

    protected function casts(): array
    {
        return ['type' => PropertyType::class];
    }

    protected static function newFactory(): PropertyFactory
    {
        return PropertyFactory::new();
    }

    /**
     * @return BelongsTo<Landlord, $this>
     */
    public function landlord(): BelongsTo
    {
        return $this->belongsTo(Landlord::class);
    }

    /**
     * @return HasMany<Unit, $this>
     */
    public function units(): HasMany
    {
        return $this->hasMany(Unit::class);
    }

    /**
     * Properties of the scope's landlord that the scope covers.
     *
     * @param  Builder<Property>  $query
     */
    public function scopeVisibleTo(Builder $query, AccessScope $scope): void
    {
        $query->where('properties.landlord_id', $scope->landlordId);

        if (! $scope->coversAllProperties()) {
            $query->whereIn('properties.id', $scope->propertyIds);
        }
    }
}
```

Replace `app/Modules/Portfolio/Models/Unit.php` with:

```php
<?php

namespace App\Modules\Portfolio\Models;

use App\Modules\Portfolio\Access\AccessScope;
use Database\Factories\UnitFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $landlord_id
 * @property int $property_id
 * @property string $label
 * @property-read Property $property
 */
class Unit extends Model
{
    /** @use HasFactory<UnitFactory> */
    use HasFactory;

    protected $fillable = ['label'];

    protected static function newFactory(): UnitFactory
    {
        return UnitFactory::new();
    }

    /**
     * @return BelongsTo<Property, $this>
     */
    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    /**
     * Units in properties the scope covers.
     *
     * @param  Builder<Unit>  $query
     */
    public function scopeVisibleTo(Builder $query, AccessScope $scope): void
    {
        $query->where('units.landlord_id', $scope->landlordId);

        if (! $scope->coversAllProperties()) {
            $query->whereIn('units.property_id', $scope->propertyIds);
        }
    }
}
```

Replace `app/Modules/Tenancy/Models/Tenant.php` with:

```php
<?php

namespace App\Modules\Tenancy\Models;

use App\Models\User;
use App\Modules\Portfolio\Access\AccessScope;
use App\Modules\Portfolio\Models\Landlord;
use Database\Factories\TenantFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $landlord_id
 * @property int|null $user_id
 * @property int|null $created_by_user_id
 * @property string $name
 * @property string $phone
 * @property string|null $email
 * @property-read Landlord $landlord
 */
class Tenant extends Model
{
    /** @use HasFactory<TenantFactory> */
    use HasFactory;

    protected $fillable = ['name', 'phone', 'email'];

    protected static function newFactory(): TenantFactory
    {
        return TenantFactory::new();
    }

    /**
     * @return BelongsTo<Landlord, $this>
     */
    public function landlord(): BelongsTo
    {
        return $this->belongsTo(Landlord::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isOffline(): bool
    {
        return $this->user_id === null;
    }

    /**
     * @return HasMany<Lease, $this>
     */
    public function leases(): HasMany
    {
        return $this->hasMany(Lease::class);
    }

    /**
     * Scope=all: every tenant of the landlord. Scope=selected: tenants with any lease (past, current,
     * upcoming) in a selected property, plus tenants the user created that have no leases yet.
     *
     * @param  Builder<Tenant>  $query
     */
    public function scopeVisibleTo(Builder $query, AccessScope $scope): void
    {
        $query->where('tenants.landlord_id', $scope->landlordId);

        if ($scope->coversAllProperties()) {
            return;
        }

        $query->where(function ($visible) use ($scope): void {
            $visible
                ->whereExists(function ($leases) use ($scope): void {
                    $leases->selectRaw('1')
                        ->from('leases')
                        ->join('units', 'units.id', '=', 'leases.unit_id')
                        ->whereColumn('leases.tenant_id', 'tenants.id')
                        ->whereIn('units.property_id', $scope->propertyIds);
                })
                ->orWhere(function ($own) use ($scope): void {
                    $own->where('tenants.created_by_user_id', $scope->userId)
                        ->whereNotExists(function ($leases): void {
                            $leases->selectRaw('1')
                                ->from('leases')
                                ->whereColumn('leases.tenant_id', 'tenants.id');
                        });
                });
        });
    }

    public function isVisibleTo(AccessScope $scope): bool
    {
        if ($this->landlord_id !== $scope->landlordId) {
            return false;
        }

        return $scope->coversAllProperties()
            || self::query()->visibleTo($scope)->whereKey($this->id)->exists();
    }
}
```

In `app/Modules/Tenancy/Models/Lease.php` add the imports `use App\Modules\Portfolio\Access\AccessScope;` and `use Illuminate\Database\Eloquent\Builder;`, and add this method after `tenant()`:

```php
    /**
     * Leases on units in properties the scope covers.
     *
     * @param  Builder<Lease>  $query
     */
    public function scopeVisibleTo(Builder $query, AccessScope $scope): void
    {
        $query->where('leases.landlord_id', $scope->landlordId);

        if (! $scope->coversAllProperties()) {
            $query->whereIn(
                'leases.unit_id',
                Unit::query()->select('units.id')->whereIn('units.property_id', $scope->propertyIds),
            );
        }
    }
```

- [ ] **Step 7: Run tests to verify they pass**

Run: `php artisan test tests/Feature/Portfolio/ManagerAccessTest.php && php artisan test`
Expected: PASS.

- [ ] **Step 8: Commit**

```bash
composer lint && composer test
git add -A
git commit -m "feat(portfolio): manager assignments, access scope and visibility scopes"
```

---

### Task 3: Landlord context for managers (resolver, chooser, dashboard, shared prop)

**Files:**
- Create: `app/Modules/Portfolio/Access/LandlordContext.php`, `app/Modules/Portfolio/Http/Controllers/LandlordContextController.php`, `app/Modules/Portfolio/routes-context.php`, `resources/js/pages/landlord/choose.tsx`
- Modify: `app/Modules/Portfolio/Http/Middleware/ResolveCurrentLandlord.php`, `app/Modules/Portfolio/PortfolioServiceProvider.php`, `app/Http/Controllers/DashboardController.php`, `app/Modules/Tenancy/Queries/LandlordOverview.php`, `app/Http/Middleware/HandleInertiaRequests.php`, `resources/js/types/auth.ts`, `resources/js/types/global.d.ts`, `resources/js/pages/landlord/dashboard.tsx`, `tests/Feature/RouteInventoryTest.php`
- Test: `tests/Feature/Portfolio/ManagerContextTest.php`, `tests/Feature/RouteInventoryTest.php`

**Interfaces:**
- Consumes: `CurrentLandlord::clear()/set()`, `LandlordAccess::flush()/forUserOrFail()`, `LandlordResolver::forOwner()`, `ManagerAssignment::active()`, `AccessScope::grants()`, `visibleTo()` scopes, `Role`.
- Produces:
  - `LandlordContext` (scoped): `const SESSION_KEY = 'manager_landlord_id'`, `resolve(Request): ?Landlord` (null = manager must choose; throws `AuthorizationException` for other roles), `choose(Request, User, int $landlordId): bool`, `accessible(User): list<array{id: int, display_name: string}>`, `managedLandlordIds(User): list<int>`
  - `PortfolioServiceProvider::LANDLORD_MIDDLEWARE = ['web', 'auth', 'phone.verified', 'active.role:landlord,manager', 'landlord.context']`, `PortfolioServiceProvider::MANAGER_CHOOSER_MIDDLEWARE = ['web', 'auth', 'phone.verified', 'active.role:manager']`
  - Routes `landlord-context.edit` (GET `/switch-landlord`, Inertia `landlord/choose` with `landlords: {id, display_name}[]`), `landlord-context.update` (PUT `/switch-landlord`, body `landlord_id`, 403 if no active assignment, redirects to `dashboard`)
  - `landlord.context` redirects managers without a resolvable landlord to `landlord-context.edit`
  - `LandlordOverview::for(AccessScope $scope): array{properties: int, units: int, occupied_units: int, vacant_units: int, tenants: int, offline_tenants: int, active_leases: int, can_view_tenants: bool, ending_soon: list<array{lease_id: int, tenant_id: int, tenant_name: string, unit_label: string, property_name: string, ends_on: string}>}`
  - `DashboardController` returns `Response|RedirectResponse`; landlord and manager active roles render `landlord/dashboard` for the resolved landlord
  - Shared Inertia prop `landlord: {id: int, display_name: string, role: 'owner'|'manager', permissions: string[], accessible: {id: int, display_name: string}[]} | null`, non-null only on routes whose gathered middleware contains `landlord.context` or on `dashboard`; TS type `LandlordContext` with the same shape; `sharedPageProps.landlord: LandlordContext | null`
  - `RouteInventoryTest::OUTSIDE_LANDLORD_CONTEXT` map (`LandlordContextController::class => 'active.role:manager'`) and `test_landlord_module_routes_carry_the_full_middleware_stack()` (all other Portfolio/Tenancy routes need `auth`, `phone.verified`, `active.role:landlord,manager`, `landlord.context`)

- [ ] **Step 1: Write failing tests**

`tests/Feature/Portfolio/ManagerContextTest.php`:

```php
<?php

namespace Tests\Feature\Portfolio;

use App\Models\User;
use App\Modules\Identity\Enums\Role;
use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Access\LandlordContext;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\ManagerScope;
use App\Modules\Portfolio\Models\Landlord;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Portfolio\PortfolioServiceProvider;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\CreatesLandlords;
use Tests\Concerns\CreatesManagers;
use Tests\TestCase;

class ManagerContextTest extends TestCase
{
    use CreatesLandlords, CreatesManagers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware(PortfolioServiceProvider::LANDLORD_MIDDLEWARE)
            ->get('/_test/context', fn () => response()->json(['id' => app(CurrentLandlord::class)->id()]));
    }

    public function test_landlord_routes_accept_owners_and_managers(): void
    {
        $this->assertContains('active.role:landlord,manager', PortfolioServiceProvider::LANDLORD_MIDDLEWARE);
    }

    public function test_manager_with_one_assignment_is_auto_selected_without_creating_a_landlord(): void
    {
        $landlord = $this->createLandlord();
        $manager = $this->createManager($landlord)->manager;

        $this->actingAs($manager)->getJson('/_test/context')->assertOk()->assertJson(['id' => $landlord->id]);

        $this->assertSame($landlord->id, session(LandlordContext::SESSION_KEY));
        $this->assertSame(1, Landlord::count());
    }

    public function test_manager_with_several_assignments_must_choose(): void
    {
        $first = $this->createLandlord();
        $second = $this->createLandlord();
        $manager = $this->createManager($first)->manager;
        $this->createManager($second, user: $manager);

        $this->actingAs($manager)->get('/_test/context')->assertRedirect(route('landlord-context.edit'));
        $this->actingAs($manager)->get(route('landlord-context.edit'))
            ->assertInertia(fn (AssertableInertia $page) => $page->component('landlord/choose')->has('landlords', 2));

        $this->actingAs($manager)->put(route('landlord-context.update'), ['landlord_id' => $second->id])
            ->assertRedirect(route('dashboard'));
        $this->actingAs($manager)->getJson('/_test/context')->assertJson(['id' => $second->id]);
    }

    public function test_manager_cannot_choose_a_landlord_without_an_active_assignment(): void
    {
        $mine = $this->createLandlord();
        $other = $this->createLandlord();
        $manager = $this->createManager($mine)->manager;

        $this->actingAs($manager)->put(route('landlord-context.update'), ['landlord_id' => $other->id])->assertForbidden();
        $this->actingAs($manager)->put(route('landlord-context.update'), [])->assertForbidden();
    }

    public function test_choice_is_rechecked_every_request_and_revocation_is_immediate(): void
    {
        $first = $this->createLandlord();
        $second = $this->createLandlord();
        $firstAssignment = $this->createManager($first);
        $manager = $firstAssignment->manager;
        $secondAssignment = $this->createManager($second, user: $manager);

        $this->actingAs($manager)->withSession([LandlordContext::SESSION_KEY => $first->id])
            ->getJson('/_test/context')->assertJson(['id' => $first->id]);

        $firstAssignment->forceFill(['revoked_at' => now()])->save();
        $this->actingAs($manager)->getJson('/_test/context')->assertJson(['id' => $second->id]);

        $secondAssignment->forceFill(['revoked_at' => now()])->save();
        $this->actingAs($manager)->get('/_test/context')->assertRedirect(route('landlord-context.edit'));
        $this->assertNull(session(LandlordContext::SESSION_KEY));
    }

    public function test_manager_without_assignments_never_creates_a_landlord(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::Manager->value);
        $user->switchRole(Role::Manager);

        $this->actingAs($user)->get('/_test/context')->assertRedirect(route('landlord-context.edit'));
        $this->actingAs($user)->get(route('dashboard'))->assertRedirect(route('landlord-context.edit'));
        $this->actingAs($user)->get(route('landlord-context.edit'))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('landlords', 0));

        $this->assertDatabaseCount('landlords', 0);
    }

    public function test_owners_cannot_use_the_manager_chooser(): void
    {
        $landlord = $this->createLandlord();

        $this->actingAs($landlord->owner)->get(route('landlord-context.edit'))->assertForbidden();
        $this->actingAs($landlord->owner)->put(route('landlord-context.update'), ['landlord_id' => $landlord->id])->assertForbidden();
    }

    public function test_shared_landlord_prop_for_manager_lists_accessible_landlords(): void
    {
        $first = $this->createLandlord();
        $second = $this->createLandlord();
        $manager = $this->createManager($first, ManagerScope::All, [LandlordPermission::TenantsView])->manager;
        $this->createManager($second, user: $manager);

        $this->actingAs($manager)->withSession([LandlordContext::SESSION_KEY => $first->id])
            ->get(route('dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('landlord/dashboard')
                ->where('landlord.id', $first->id)
                ->where('landlord.role', 'manager')
                ->where('landlord.permissions', ['tenants.view'])
                ->has('landlord.accessible', 2));
    }

    public function test_owner_shared_prop_has_owner_role_and_all_permissions(): void
    {
        $landlord = $this->createLandlord();

        $this->actingAs($landlord->owner)->get(route('dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('landlord.role', 'owner')
                ->has('landlord.permissions', count(LandlordPermission::cases()))
                ->has('landlord.accessible', 1)
                ->where('landlord.accessible.0.id', $landlord->id));
    }

    public function test_shared_landlord_prop_is_only_sent_on_landlord_context_routes(): void
    {
        $landlord = $this->createLandlord();

        $this->actingAs($landlord->owner)->get(route('dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('landlord.id', $landlord->id));

        // CurrentLandlord stays resolved between requests inside one test (and under Octane); the prop must not leak.
        $this->actingAs($landlord->owner)->get(route('profile.edit'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('landlord', null));
    }

    public function test_manager_dashboard_is_limited_to_visible_records(): void
    {
        $this->travelTo(Carbon::parse('2027-11-15 10:00:00', 'Africa/Lagos'));
        $landlord = $this->createLandlord();
        $a = Property::factory()->for($landlord)->create();
        $b = Property::factory()->for($landlord)->create();
        $unitA = Unit::factory()->for($a)->create();
        Unit::factory()->for($b)->count(2)->create();
        $tenant = Tenant::factory()->for($landlord)->create(['name' => 'Chinedu']);
        Lease::factory()->for($unitA)->for($tenant)->create(['starts_on' => '2027-01-01', 'ends_on' => '2027-12-31']);
        Tenant::factory()->for($landlord)->create();
        $manager = $this->createManager($landlord, ManagerScope::Selected, [LandlordPermission::TenantsView], [$a])->manager;

        $this->actingAs($manager)->get(route('dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('landlord/dashboard')
                ->where('overview.properties', 1)
                ->where('overview.units', 1)
                ->where('overview.occupied_units', 1)
                ->where('overview.vacant_units', 0)
                ->where('overview.tenants', 1)
                ->where('overview.active_leases', 1)
                ->where('overview.can_view_tenants', true)
                ->has('overview.ending_soon', 1)
                ->where('overview.ending_soon.0.tenant_name', 'Chinedu'));
    }

    public function test_manager_without_tenants_view_gets_no_tenant_figures(): void
    {
        $this->travelTo(Carbon::parse('2027-11-15 10:00:00', 'Africa/Lagos'));
        $landlord = $this->createLandlord();
        $unit = Unit::factory()->for(Property::factory()->for($landlord))->create();
        Lease::factory()->for($unit)->create(['starts_on' => '2027-01-01', 'ends_on' => '2027-12-31']);
        $manager = $this->createManager($landlord)->manager;

        $this->actingAs($manager)->get(route('dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('overview.units', 1)
                ->where('overview.can_view_tenants', false)
                ->where('overview.tenants', 0)
                ->has('overview.ending_soon', 0));
    }
}
```

Replace `tests/Feature/RouteInventoryTest.php` with:

```php
<?php

namespace Tests\Feature;

use App\Modules\Portfolio\Http\Controllers\LandlordContextController;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class RouteInventoryTest extends TestCase
{
    /**
     * Portfolio/Tenancy controllers that deliberately run outside landlord.context, with the role gate they need.
     *
     * @var array<class-string, string>
     */
    private const OUTSIDE_LANDLORD_CONTEXT = [
        LandlordContextController::class => 'active.role:manager',
    ];

    public function test_landlord_module_routes_carry_the_full_middleware_stack(): void
    {
        $checked = 0;

        foreach (Route::getRoutes()->getRoutes() as $route) {
            /** @var RoutingRoute $route */
            $controller = $route->getControllerClass();

            if ($controller === null || ! str_starts_with($controller, 'App\\Modules\\Portfolio\\') && ! str_starts_with($controller, 'App\\Modules\\Tenancy\\')) {
                continue;
            }

            $middleware = $route->gatherMiddleware();
            $label = $route->methods()[0].' /'.$route->uri();

            foreach (['auth', 'phone.verified'] as $required) {
                $this->assertContains($required, $middleware, "{$label} is missing {$required}");
            }

            if (array_key_exists($controller, self::OUTSIDE_LANDLORD_CONTEXT)) {
                $this->assertContains(self::OUTSIDE_LANDLORD_CONTEXT[$controller], $middleware, "{$label} has the wrong role gate");
                $this->assertNotContains('landlord.context', $middleware, "{$label} must not resolve a landlord");
            } else {
                $this->assertContains('active.role:landlord,manager', $middleware, "{$label} is missing active.role:landlord,manager");
                $this->assertContains('landlord.context', $middleware, "{$label} is missing landlord.context");
            }

            $checked++;
        }

        $this->assertGreaterThan(0, $checked);
    }
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test tests/Feature/Portfolio/ManagerContextTest.php tests/Feature/RouteInventoryTest.php`
Expected: FAIL: `RouteInventoryTest` reports `GET /properties is missing active.role:landlord,manager`; `active.role:landlord,manager` missing from the middleware list, `Class "App\Modules\Portfolio\Access\LandlordContext" not found`, `Route [landlord-context.edit] not defined`.

- [ ] **Step 3: Implement LandlordContext and wire the middleware**

`app/Modules/Portfolio/Access/LandlordContext.php`:

```php
<?php

namespace App\Modules\Portfolio\Access;

use App\Models\User;
use App\Modules\Identity\Enums\Role;
use App\Modules\Portfolio\Models\Landlord;
use App\Modules\Portfolio\Models\ManagerAssignment;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;

/**
 * Resolves the landlord a request acts for. Shared by the landlord.context middleware and the dashboard.
 */
final class LandlordContext
{
    public const SESSION_KEY = 'manager_landlord_id';

    public function __construct(
        private readonly CurrentLandlord $current,
        private readonly LandlordAccess $access,
        private readonly LandlordResolver $resolver,
    ) {}

    /**
     * Owners get their own landlord (created on first use). Managers get the landlord chosen in the session,
     * re-validated against an active assignment on every call; with exactly one active assignment it is
     * chosen automatically. Managers never create a landlord. Returns null when a manager must choose.
     *
     * @throws AuthorizationException when the active role has no landlord context
     */
    public function resolve(Request $request): ?Landlord
    {
        $this->current->clear();
        $this->access->flush();

        $user = $request->user();

        if (! $user instanceof User) {
            throw new AuthorizationException;
        }

        $landlord = match ($user->activeRole()) {
            Role::Landlord => $this->resolver->forOwner($user),
            Role::Manager => $this->forManager($request, $user),
            default => throw new AuthorizationException,
        };

        if ($landlord !== null) {
            $this->current->set($landlord);
        }

        return $landlord;
    }

    public function choose(Request $request, User $user, int $landlordId): bool
    {
        if (! in_array($landlordId, $this->managedLandlordIds($user), true)) {
            return false;
        }

        $request->session()->put(self::SESSION_KEY, $landlordId);

        return true;
    }

    /**
     * Landlords the user can act for in their active role.
     *
     * @return list<array{id: int, display_name: string}>
     */
    public function accessible(User $user): array
    {
        $query = $user->activeRole() === Role::Manager
            ? Landlord::query()->whereIn('id', $this->managedLandlordIds($user))
            : Landlord::query()->where('owner_user_id', $user->id);

        return $query->orderBy('display_name')
            ->get(['id', 'display_name'])
            ->map(fn (Landlord $landlord) => ['id' => $landlord->id, 'display_name' => $landlord->display_name])
            ->values()
            ->all();
    }

    /**
     * @return list<int>
     */
    public function managedLandlordIds(User $user): array
    {
        return ManagerAssignment::query()
            ->active()
            ->where('manager_user_id', $user->id)
            ->orderBy('landlord_id')
            ->pluck('landlord_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    private function forManager(Request $request, User $user): ?Landlord
    {
        $ids = $this->managedLandlordIds($user);
        $chosen = $request->session()->get(self::SESSION_KEY);
        $chosen = is_numeric($chosen) ? (int) $chosen : null;

        if ($chosen === null || ! in_array($chosen, $ids, true)) {
            if (count($ids) !== 1) {
                $request->session()->forget(self::SESSION_KEY);

                return null;
            }

            $chosen = $ids[0];
            $request->session()->put(self::SESSION_KEY, $chosen);
        }

        return Landlord::query()->findOrFail($chosen);
    }
}
```

Replace `app/Modules/Portfolio/Http/Middleware/ResolveCurrentLandlord.php` with:

```php
<?php

namespace App\Modules\Portfolio\Http\Middleware;

use App\Modules\Portfolio\Access\LandlordContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveCurrentLandlord
{
    public function __construct(private readonly LandlordContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->context->resolve($request) === null) {
            return redirect()->route('landlord-context.edit');
        }

        return $next($request);
    }
}
```

`app/Modules/Portfolio/routes-context.php`:

```php
<?php

use App\Modules\Portfolio\Http\Controllers\LandlordContextController;
use Illuminate\Support\Facades\Route;

// Manager-only routes outside landlord.context: choose which landlord to act for.
Route::get('switch-landlord', [LandlordContextController::class, 'edit'])->name('landlord-context.edit');
Route::put('switch-landlord', [LandlordContextController::class, 'update'])->name('landlord-context.update');
```

`app/Modules/Portfolio/Http/Controllers/LandlordContextController.php`:

```php
<?php

namespace App\Modules\Portfolio\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Portfolio\Access\LandlordContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class LandlordContextController extends Controller
{
    public function __construct(private readonly LandlordContext $context) {}

    public function edit(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        return Inertia::render('landlord/choose', ['landlords' => $this->context->accessible($user)]);
    }

    public function update(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        abort_unless($this->context->choose($request, $user, $request->integer('landlord_id')), 403);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Switched landlord.']);

        return to_route('dashboard');
    }
}
```

Replace `app/Modules/Portfolio/PortfolioServiceProvider.php` with:

```php
<?php

namespace App\Modules\Portfolio;

use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Access\LandlordContext;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Portfolio\Policies\PropertyPolicy;
use App\Modules\Portfolio\Policies\UnitPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class PortfolioServiceProvider extends ServiceProvider
{
    /** @var list<string> */
    public const LANDLORD_MIDDLEWARE = ['web', 'auth', 'phone.verified', 'active.role:landlord,manager', 'landlord.context'];

    /** @var list<string> */
    public const MANAGER_CHOOSER_MIDDLEWARE = ['web', 'auth', 'phone.verified', 'active.role:manager'];

    public function register(): void
    {
        $this->app->scoped(CurrentLandlord::class);
        $this->app->scoped(LandlordAccess::class);
        $this->app->scoped(LandlordContext::class);
    }

    public function boot(): void
    {
        Gate::policy(Property::class, PropertyPolicy::class);
        Gate::policy(Unit::class, UnitPolicy::class);

        Route::middleware(self::LANDLORD_MIDDLEWARE)->group(__DIR__.'/routes.php');
        Route::middleware(self::MANAGER_CHOOSER_MIDDLEWARE)->group(__DIR__.'/routes-context.php');
    }
}
```

- [ ] **Step 4: Dashboard, overview and shared prop**

Replace `app/Http/Controllers/DashboardController.php` with:

```php
<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Modules\Identity\Enums\Role;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Access\LandlordContext;
use App\Modules\Tenancy\Queries\LandlordOverview;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(
        Request $request,
        LandlordContext $context,
        LandlordAccess $access,
        LandlordOverview $overview,
    ): Response|RedirectResponse {
        $user = $request->user();
        $role = $user instanceof User ? $user->activeRole() : null;

        if ($user instanceof User && ($role === Role::Landlord || $role === Role::Manager)) {
            if ($context->resolve($request) === null) {
                return to_route('landlord-context.edit');
            }

            return Inertia::render('landlord/dashboard', [
                'overview' => $overview->for($access->forUserOrFail($user)),
            ]);
        }

        return Inertia::render('dashboard');
    }
}
```

Replace `app/Modules/Tenancy/Queries/LandlordOverview.php` with:

```php
<?php

namespace App\Modules\Tenancy\Queries;

use App\Modules\Portfolio\Access\AccessScope;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\BusinessDate;

final class LandlordOverview
{
    public const ENDING_SOON_DAYS = 60;

    /**
     * Portfolio figures limited to what the scope can see. Tenant figures need tenants.view.
     *
     * @return array{properties: int, units: int, occupied_units: int, vacant_units: int, tenants: int, offline_tenants: int, active_leases: int, can_view_tenants: bool, ending_soon: list<array{lease_id: int, tenant_id: int, tenant_name: string, unit_label: string, property_name: string, ends_on: string}>}
     */
    public function for(AccessScope $scope): array
    {
        $today = BusinessDate::today();
        $canViewTenants = $scope->grants(LandlordPermission::TenantsView);

        $units = Unit::query()->visibleTo($scope)->count();
        $activeLeases = Lease::query()->visibleTo($scope)->where('leases.status', LeaseStatus::Active->value);
        // The leases_one_active_per_unit index guarantees one active lease per unit,
        // so the active lease count is also the occupied unit count.
        $activeCount = (clone $activeLeases)->count();

        $endingSoon = ! $canViewTenants ? [] : array_values((clone $activeLeases)
            ->whereBetween('leases.ends_on', [$today->toDateString(), $today->addDays(self::ENDING_SOON_DAYS)->toDateString()])
            ->with(['tenant', 'unit.property'])
            ->orderBy('leases.ends_on')
            ->limit(10)
            ->get()
            ->map(fn (Lease $lease) => [
                'lease_id' => $lease->id,
                'tenant_id' => $lease->tenant_id,
                'tenant_name' => $lease->tenant->name,
                'unit_label' => $lease->unit->label,
                'property_name' => $lease->unit->property->name,
                'ends_on' => $lease->ends_on->toDateString(),
            ])
            ->all());

        return [
            'properties' => Property::query()->visibleTo($scope)->count(),
            'units' => $units,
            'occupied_units' => $activeCount,
            'vacant_units' => $units - $activeCount,
            'tenants' => $canViewTenants ? Tenant::query()->visibleTo($scope)->count() : 0,
            'offline_tenants' => $canViewTenants ? Tenant::query()->visibleTo($scope)->whereNull('tenants.user_id')->count() : 0,
            'active_leases' => $activeCount,
            'can_view_tenants' => $canViewTenants,
            'ending_soon' => $endingSoon,
        ];
    }
}
```

In `app/Http/Middleware/HandleInertiaRequests.php` add the imports `use App\Models\User;`, `use App\Modules\Portfolio\Access\LandlordAccess;`, `use App\Modules\Portfolio\Access\LandlordContext;`, `use Illuminate\Routing\Route;`, and replace:

```php
            'landlord' => function () {
                $current = app(CurrentLandlord::class);

                return $current->isResolved()
                    ? ['id' => $current->get()->id, 'display_name' => $current->get()->display_name]
                    : null;
            },
```

with:

```php
            'landlord' => function () use ($request) {
                $current = app(CurrentLandlord::class);
                $user = $request->user();
                $route = $request->route();
                $inLandlordContext = $route instanceof Route
                    && (in_array('landlord.context', $route->gatherMiddleware(), true) || $route->getName() === 'dashboard');

                if (! $inLandlordContext || ! $current->isResolved() || ! $user instanceof User) {
                    return null;
                }

                $scope = app(LandlordAccess::class)->forUser($user);

                if ($scope === null) {
                    return null;
                }

                return [
                    'id' => $current->get()->id,
                    'display_name' => $current->get()->display_name,
                    'role' => $scope->owner ? 'owner' : 'manager',
                    'permissions' => $scope->permissionValues(),
                    'accessible' => app(LandlordContext::class)->accessible($user),
                ];
            },
```

- [ ] **Step 5: Frontend types, chooser page, dashboard**

In `resources/js/types/auth.ts` replace:

```ts
export type LandlordContext = {
    id: number;
    display_name: string;
};
```

with:

```ts
export type LandlordSummary = {
    id: number;
    display_name: string;
};

export type LandlordContext = LandlordSummary & {
    role: 'owner' | 'manager';
    permissions: string[];
    accessible: LandlordSummary[];
};
```

Replace `resources/js/types/global.d.ts` with:

```ts
import type { Auth, LandlordContext } from '@/types/auth';

declare module 'react' {
    interface InputHTMLAttributes<T> {
        passwordrules?: string;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            auth: Auth;
            landlord: LandlordContext | null;
            sidebarOpen: boolean;
            [key: string]: unknown;
        };
    }
}
```

`resources/js/pages/landlord/choose.tsx`:

```tsx
import { Form, Head } from '@inertiajs/react';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import { edit, update } from '@/routes/landlord-context';
import type { LandlordSummary } from '@/types';

type Props = { landlords: LandlordSummary[] };

export default function ChooseLandlord({ landlords }: Props) {
    return (
        <>
            <Head title="Choose landlord" />
            <div className="max-w-xl space-y-6 p-4">
                <Heading
                    title="Who are you working for?"
                    description="Choose the landlord whose properties you want to manage. You can switch at any time from the sidebar."
                />
                {landlords.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        No landlord has given you access yet. Ask them to send
                        you an invite.
                    </p>
                ) : (
                    <ul className="divide-y rounded-md border">
                        {landlords.map((landlord) => (
                            <li
                                key={landlord.id}
                                className="flex items-center justify-between p-3"
                            >
                                <span className="font-medium">
                                    {landlord.display_name}
                                </span>
                                <Form {...update.form()}>
                                    {({ processing }) => (
                                        <>
                                            <input
                                                type="hidden"
                                                name="landlord_id"
                                                value={landlord.id}
                                            />
                                            <Button
                                                size="sm"
                                                disabled={processing}
                                                data-test={`choose-landlord-${landlord.id}`}
                                            >
                                                Continue
                                            </Button>
                                        </>
                                    )}
                                </Form>
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </>
    );
}

ChooseLandlord.layout = {
    breadcrumbs: [{ title: 'Choose landlord', href: edit() }],
};
```

Replace `resources/js/pages/landlord/dashboard.tsx` with:

```tsx
import { Head, Link } from '@inertiajs/react';
import Heading from '@/components/heading';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { dashboard } from '@/routes';
import { index as propertiesIndex } from '@/routes/properties';
import { show as showTenant } from '@/routes/tenants';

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

export default function LandlordDashboard({
    overview,
}: {
    overview: Overview;
}) {
    return (
        <>
            <Head title="Dashboard" />
            <div className="space-y-6 p-4">
                <Heading title="Overview" />

                {overview.properties === 0 ? (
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

- [ ] **Step 6: Run tests to verify they pass**

Run: `php artisan test tests/Feature/Portfolio/ManagerContextTest.php && php artisan test`
Expected: PASS (`RouteInventoryTest` included; existing `LandlordContextTest` and `LandlordDashboardTest` still pass: owners resolve as before).

- [ ] **Step 7: Commit**

```bash
composer lint && composer test
npm run check:fix && npm run build && npm run types:check
git add -A
git commit -m "feat(portfolio): landlord context for managers with chooser, scoped dashboard and shared access prop"
```

---

### Task 4: Scope-aware properties and units, manager audit, `can` props

**Files:**
- Create: `app/Modules/Portfolio/Access/ManagerAudit.php`
- Modify: `app/Modules/Portfolio/Policies/PropertyPolicy.php`, `app/Modules/Portfolio/Policies/UnitPolicy.php`, `app/Modules/Portfolio/Http/Controllers/PropertyController.php`, `app/Modules/Portfolio/Http/Controllers/UnitController.php`, `resources/js/pages/properties/index.tsx`, `resources/js/pages/properties/show.tsx`, `resources/js/pages/properties/edit.tsx`, `resources/js/pages/units/edit.tsx`
- Test: `tests/Feature/Portfolio/ManagerPortfolioAccessTest.php`

**Interfaces:**
- Consumes: `LandlordAccess::forUser()/forUserOrFail()/isOwner()`, `AccessScope::includes()/canManageProperty()/canCreateProperties()/grants()`, `Property::visibleTo()`, `Unit::visibleTo()`, `UnitOccupancy`, `AuditLogger::record()`, `CurrentLandlord`.
- Produces:
  - `ManagerAudit::record(User $actor, string $action, Model $subject, array $before = [], array $after = []): void` (no-op for the owner of the current landlord; otherwise `AuditLogger::record(..., landlordId: current)`)
  - `PropertyPolicy`: `viewAny` = any access to the current landlord; `create` = `canCreateProperties()`; `view` = `includes(landlord_id, id)`; `update` = `canManageProperty(landlord_id, id)`; `delete` = owner only
  - `UnitPolicy`: `update` = `canManageProperty(unit.landlord_id, unit.property_id)`; `delete` = owner only
  - Audit actions `property.created`, `property.updated`, `unit.created`, `unit.updated`
  - Inertia props: `properties/index` `can: {create: bool}`; `properties/show` `can: {update: bool, manage_units: bool, create_lease: bool}` (`create_lease` = `tenants.view` + `leases.manage`) and unit rows with `tenant_name` only when the scope grants `tenants.view` (else `null`; `occupied` is always sent); `properties/edit` `can: {delete: bool}`; `units/edit` `can: {delete: bool}`

- [ ] **Step 1: Write failing tests**

`tests/Feature/Portfolio/ManagerPortfolioAccessTest.php`:

```php
<?php

namespace Tests\Feature\Portfolio;

use App\Modules\Admin\Models\AuditLog;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\ManagerScope;
use App\Modules\Portfolio\Models\Landlord;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Models\Lease;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\CreatesLandlords;
use Tests\Concerns\CreatesManagers;
use Tests\TestCase;

class ManagerPortfolioAccessTest extends TestCase
{
    use CreatesLandlords, CreatesManagers, RefreshDatabase;

    /**
     * @return array{Landlord, Property, Property}
     */
    private function landlordWithTwoProperties(): array
    {
        $landlord = $this->createLandlord();

        return [
            $landlord,
            Property::factory()->for($landlord)->create(['name' => 'A Court']),
            Property::factory()->for($landlord)->create(['name' => 'B Court']),
        ];
    }

    public function test_view_only_manager_sees_selected_properties_without_edit_rights(): void
    {
        [$landlord, $a, $b] = $this->landlordWithTwoProperties();
        $unit = Unit::factory()->for($a)->create(['label' => 'Flat 1']);
        Lease::factory()->for($unit)->create();
        $manager = $this->createManager($landlord, ManagerScope::Selected, [], [$a])->manager;

        $this->actingAs($manager)->get(route('properties.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('properties', 1)
                ->where('properties.0.id', $a->id)
                ->where('can.create', false));
        $this->actingAs($manager)->get(route('properties.show', $a))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('units', 1)
                ->where('units.0.occupied', true)
                ->where('units.0.tenant_name', null)
                ->where('can.update', false)
                ->where('can.manage_units', false)
                ->where('can.create_lease', false));
        $this->actingAs($manager)->get(route('properties.show', $b))->assertForbidden();
        $this->actingAs($manager)->get(route('properties.edit', $a))->assertForbidden();
        $this->actingAs($manager)->get(route('properties.create'))->assertForbidden();
        $this->actingAs($manager)->post(route('properties.store'), ['name' => '', 'type' => 'bogus'])->assertForbidden();
        $this->actingAs($manager)->post(route('properties.units.store', $a), ['label' => 'Flat 9'])->assertForbidden();

        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_selected_manager_with_properties_manage_edits_selected_properties_and_units(): void
    {
        [$landlord, $a, $b] = $this->landlordWithTwoProperties();
        $unit = Unit::factory()->for($a)->create(['label' => 'Flat 1']);
        $manager = $this->createManager($landlord, ManagerScope::Selected, [LandlordPermission::PropertiesManage], [$a])->manager;

        $this->actingAs($manager)->get(route('properties.show', $a))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.update', true)->where('can.manage_units', true));
        $this->actingAs($manager)->get(route('properties.edit', $a))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.delete', false));
        $this->actingAs($manager)->get(route('units.edit', $unit))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.delete', false));

        $this->actingAs($manager)->put(route('properties.update', $a), [
            'name' => 'A Renamed', 'address' => $a->address, 'type' => 'house',
        ])->assertRedirect(route('properties.show', $a));
        $this->actingAs($manager)->post(route('properties.units.store', $a), ['label' => 'Flat 2'])
            ->assertRedirect(route('properties.show', $a));
        $this->actingAs($manager)->put(route('units.update', $unit), ['label' => 'Flat 1A'])
            ->assertRedirect(route('properties.show', $a));

        $this->actingAs($manager)->put(route('properties.update', $b), ['name' => 'x', 'address' => 'y', 'type' => 'house'])->assertForbidden();
        $this->actingAs($manager)->post(route('properties.store'), ['name' => 'New', 'address' => 'Somewhere', 'type' => 'house'])->assertForbidden();
        $this->actingAs($manager)->delete(route('properties.destroy', $a))->assertForbidden();
        $this->actingAs($manager)->delete(route('units.destroy', $unit))->assertForbidden();

        $log = AuditLog::query()->where('action', 'property.updated')->firstOrFail();
        $this->assertSame($manager->id, $log->actor_user_id);
        $this->assertSame($landlord->id, $log->landlord_id);
        $this->assertSame($a->id, $log->subject_id);
        $this->assertSame('A Court', $log->before['name'] ?? null);
        $this->assertSame('A Renamed', $log->after['name'] ?? null);
        $this->assertSame(1, AuditLog::query()->where('action', 'unit.created')->where('landlord_id', $landlord->id)->count());
        $unitLog = AuditLog::query()->where('action', 'unit.updated')->firstOrFail();
        $this->assertSame(['label' => 'Flat 1'], $unitLog->before);
        $this->assertSame(['label' => 'Flat 1A'], $unitLog->after);
    }

    public function test_all_scope_manager_with_properties_manage_can_create_properties(): void
    {
        $landlord = $this->createLandlord();
        $manager = $this->createManager($landlord, ManagerScope::All, [LandlordPermission::PropertiesManage])->manager;

        $this->actingAs($manager)->get(route('properties.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.create', true));
        $this->actingAs($manager)->post(route('properties.store'), [
            'name' => 'Palm Court', 'address' => '12 Admiralty Way', 'type' => 'house',
        ])->assertRedirect();

        $property = Property::query()->where('name', 'Palm Court')->firstOrFail();
        $this->assertSame($landlord->id, $property->landlord_id);
        $log = AuditLog::query()->where('action', 'property.created')->firstOrFail();
        $this->assertSame($manager->id, $log->actor_user_id);
        $this->assertSame($landlord->id, $log->landlord_id);
        $this->assertDatabaseCount('landlords', 1);
    }

    public function test_owner_sees_every_action_and_owner_writes_are_not_audited(): void
    {
        $landlord = $this->createLandlord();
        $property = Property::factory()->for($landlord)->create();
        $unit = Unit::factory()->for($property)->create();
        $owner = $landlord->owner;

        $this->actingAs($owner)->get(route('properties.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.create', true));
        $this->actingAs($owner)->get(route('properties.show', $property))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('can.update', true)
                ->where('can.manage_units', true)
                ->where('can.create_lease', true));
        $this->actingAs($owner)->get(route('properties.edit', $property))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.delete', true));
        $this->actingAs($owner)->get(route('units.edit', $unit))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.delete', true));
        $this->actingAs($owner)->put(route('properties.update', $property), [
            'name' => 'Renamed', 'address' => 'Address', 'type' => 'house',
        ])->assertRedirect();

        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_manager_of_another_landlord_cannot_reach_this_landlords_property(): void
    {
        [, $a] = $this->landlordWithTwoProperties();
        $other = $this->createLandlord();
        $manager = $this->createManager($other, ManagerScope::All, [LandlordPermission::PropertiesManage])->manager;

        $this->actingAs($manager)->get(route('properties.show', $a))->assertForbidden();
        $this->actingAs($manager)->put(route('properties.update', $a), ['name' => '', 'type' => 'bogus'])->assertForbidden();
        $this->actingAs($manager)->get(route('properties.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('properties', 0));
    }
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test tests/Feature/Portfolio/ManagerPortfolioAccessTest.php`
Expected: FAIL: managers get 403 on `properties.index` (policies are owner-only) and `can` props are missing.

- [ ] **Step 3: ManagerAudit and policies**

`app/Modules/Portfolio/Access/ManagerAudit.php`:

```php
<?php

namespace App\Modules\Portfolio\Access;

use App\Models\User;
use App\Modules\Admin\Audit\AuditLogger;
use Illuminate\Database\Eloquent\Model;

/**
 * Audits writes a manager makes on a landlord's behalf. The owner's own writes are not recorded here.
 */
final class ManagerAudit
{
    public function __construct(
        private readonly CurrentLandlord $current,
        private readonly LandlordAccess $access,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    public function record(User $actor, string $action, Model $subject, array $before = [], array $after = []): void
    {
        $landlordId = $this->current->get()->id;

        if ($this->access->isOwner($actor, $landlordId)) {
            return;
        }

        $this->audit->record($action, $subject, $before, $after, $landlordId);
    }
}
```

Replace `app/Modules/Portfolio/Policies/PropertyPolicy.php` with:

```php
<?php

namespace App\Modules\Portfolio\Policies;

use App\Models\User;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Models\Property;

class PropertyPolicy
{
    public function __construct(private readonly LandlordAccess $access) {}

    /**
     * Owners and every active manager of the current landlord may list (their visible) properties.
     */
    public function viewAny(User $user): bool
    {
        return $this->access->forUser($user) !== null;
    }

    public function create(User $user): bool
    {
        return $this->access->forUser($user)?->canCreateProperties() ?? false;
    }

    public function view(User $user, Property $property): bool
    {
        return $this->access->forUser($user)?->includes($property->landlord_id, $property->id) ?? false;
    }

    public function update(User $user, Property $property): bool
    {
        return $this->access->forUser($user)?->canManageProperty($property->landlord_id, $property->id) ?? false;
    }

    public function delete(User $user, Property $property): bool
    {
        return $this->access->isOwner($user, $property->landlord_id);
    }
}
```

Replace `app/Modules/Portfolio/Policies/UnitPolicy.php` with:

```php
<?php

namespace App\Modules\Portfolio\Policies;

use App\Models\User;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Models\Unit;

class UnitPolicy
{
    public function __construct(private readonly LandlordAccess $access) {}

    public function update(User $user, Unit $unit): bool
    {
        return $this->access->forUser($user)?->canManageProperty($unit->landlord_id, $unit->property_id) ?? false;
    }

    public function delete(User $user, Unit $unit): bool
    {
        return $this->access->isOwner($user, $unit->landlord_id);
    }
}
```

- [ ] **Step 4: Controllers**

Replace `app/Modules/Portfolio/Http/Controllers/PropertyController.php` with:

```php
<?php

namespace App\Modules\Portfolio\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Portfolio\Access\AccessScope;
use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Access\ManagerAudit;
use App\Modules\Portfolio\Contracts\UnitOccupancy;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\PropertyType;
use App\Modules\Portfolio\Http\Requests\PropertyRequest;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class PropertyController extends Controller
{
    public function __construct(
        private readonly CurrentLandlord $current,
        private readonly LandlordAccess $access,
        private readonly ManagerAudit $audit,
        private readonly UnitOccupancy $occupancy,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Property::class);

        $scope = $this->scope($request);

        $properties = Property::query()
            ->visibleTo($scope)
            ->withCount('units')
            ->orderBy('name')
            ->get()
            ->map(fn (Property $property) => [
                'id' => $property->id,
                'name' => $property->name,
                'address' => $property->address,
                'type_label' => $property->type->label(),
                'units_count' => (int) $property->units_count,
            ]);

        return Inertia::render('properties/index', [
            'properties' => $properties,
            'can' => ['create' => $scope->canCreateProperties()],
        ]);
    }

    public function create(): Response
    {
        Gate::authorize('create', Property::class);

        return Inertia::render('properties/create', ['types' => PropertyType::options()]);
    }

    public function store(PropertyRequest $request): RedirectResponse
    {
        Gate::authorize('create', Property::class);

        $property = new Property($request->validated());
        $property->landlord_id = $this->current->get()->id;
        $property->save();

        $this->audit->record($this->user($request), 'property.created', $property, after: $this->auditable($property));

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Property added.']);

        return to_route('properties.show', $property);
    }

    public function show(Request $request, Property $property): Response
    {
        Gate::authorize('view', $property);

        $scope = $this->scope($request);
        $units = Unit::query()->visibleTo($scope)->where('property_id', $property->id)->orderBy('label')->get();
        $occupants = $this->occupancy->occupants($units->map(fn (Unit $unit) => $unit->id)->all());
        $canManage = $scope->canManageProperty($property->landlord_id, $property->id);

        return Inertia::render('properties/show', [
            'property' => $this->detail($property),
            'units' => $units->map(fn (Unit $unit) => [
                'id' => $unit->id,
                'label' => $unit->label,
                'occupied' => array_key_exists($unit->id, $occupants),
                'tenant_name' => $scope->grants(LandlordPermission::TenantsView) ? ($occupants[$unit->id] ?? null) : null,
            ]),
            'can' => [
                'update' => $canManage,
                'manage_units' => $canManage,
                'create_lease' => $scope->grants(LandlordPermission::TenantsView) && $scope->grants(LandlordPermission::LeasesManage),
            ],
        ]);
    }

    public function edit(Property $property): Response
    {
        Gate::authorize('update', $property);

        return Inertia::render('properties/edit', [
            'property' => $this->detail($property),
            'types' => PropertyType::options(),
            'can' => ['delete' => Gate::allows('delete', $property)],
        ]);
    }

    public function update(PropertyRequest $request, Property $property): RedirectResponse
    {
        Gate::authorize('update', $property);

        $before = $this->auditable($property);
        $property->update($request->validated());

        $this->audit->record($this->user($request), 'property.updated', $property, $before, $this->auditable($property));

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Property updated.']);

        return to_route('properties.show', $property);
    }

    public function destroy(Property $property): RedirectResponse
    {
        Gate::authorize('delete', $property);

        if ($property->units()->exists()) {
            return back()->withErrors(['property' => 'Remove all units before deleting this property.']);
        }

        try {
            $property->delete();
        } catch (Throwable $e) {
            if (! $e instanceof QueryException || $e->getCode() !== '23503') {
                throw $e;
            }

            return back()->withErrors(['property' => 'Remove all units before deleting this property.']);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Property deleted.']);

        return to_route('properties.index');
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }

    private function scope(Request $request): AccessScope
    {
        return $this->access->forUserOrFail($this->user($request));
    }

    /**
     * @return array{id: int, name: string, address: string, type: string, type_label: string}
     */
    private function detail(Property $property): array
    {
        return [
            'id' => $property->id,
            'name' => $property->name,
            'address' => $property->address,
            'type' => $property->type->value,
            'type_label' => $property->type->label(),
        ];
    }

    /**
     * @return array{name: string, address: string, type: string}
     */
    private function auditable(Property $property): array
    {
        return ['name' => $property->name, 'address' => $property->address, 'type' => $property->type->value];
    }
}
```

Replace `app/Modules/Portfolio/Http/Controllers/UnitController.php` with:

```php
<?php

namespace App\Modules\Portfolio\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Portfolio\Access\ManagerAudit;
use App\Modules\Portfolio\Contracts\UnitOccupancy;
use App\Modules\Portfolio\Http\Requests\UnitRequest;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class UnitController extends Controller
{
    public function __construct(
        private readonly ManagerAudit $audit,
        private readonly UnitOccupancy $occupancy,
    ) {}

    public function store(UnitRequest $request, Property $property): RedirectResponse
    {
        Gate::authorize('update', $property);

        $unit = new Unit($request->validated());
        $unit->landlord_id = $property->landlord_id;
        $unit->property_id = $property->id;
        $unit->save();

        /** @var User $user */
        $user = $request->user();
        $this->audit->record($user, 'unit.created', $unit, after: ['label' => $unit->label, 'property_id' => $unit->property_id]);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Unit added.']);

        return to_route('properties.show', $property);
    }

    public function edit(Unit $unit): Response
    {
        Gate::authorize('update', $unit);

        return Inertia::render('units/edit', [
            'unit' => ['id' => $unit->id, 'label' => $unit->label],
            'property' => ['id' => $unit->property->id, 'name' => $unit->property->name],
            'can' => ['delete' => Gate::allows('delete', $unit)],
        ]);
    }

    public function update(UnitRequest $request, Unit $unit): RedirectResponse
    {
        Gate::authorize('update', $unit);

        $before = ['label' => $unit->label];
        $unit->update($request->validated());

        /** @var User $user */
        $user = $request->user();
        $this->audit->record($user, 'unit.updated', $unit, $before, ['label' => $unit->label]);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Unit updated.']);

        return to_route('properties.show', $unit->property_id);
    }

    public function destroy(Unit $unit): RedirectResponse
    {
        Gate::authorize('delete', $unit);

        if ($this->occupancy->hasLeaseHistory($unit->id)) {
            return back()->withErrors(['unit' => 'This unit has lease history and cannot be deleted.']);
        }

        $propertyId = $unit->property_id;
        try {
            $unit->delete();
        } catch (Throwable $e) {
            if (! $e instanceof QueryException || $e->getCode() !== '23503') {
                throw $e;
            }

            return back()->withErrors(['unit' => 'This unit has lease history and cannot be deleted.']);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Unit deleted.']);

        return to_route('properties.show', $propertyId);
    }
}
```

- [ ] **Step 5: Frontend `can` props**

Replace `resources/js/pages/properties/index.tsx` with:

```tsx
import { Head, Link } from '@inertiajs/react';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import { create, index, show } from '@/routes/properties';
import type { PropertySummary } from '@/types';

type Props = { properties: PropertySummary[]; can: { create: boolean } };

export default function PropertiesIndex({ properties, can }: Props) {
    return (
        <>
            <Head title="Properties" />
            <div className="space-y-6 p-4">
                <div className="flex items-start justify-between gap-4">
                    <Heading
                        title="Properties"
                        description="Buildings and houses you rent out"
                    />
                    {can.create && (
                        <Button asChild>
                            <Link href={create()}>Add property</Link>
                        </Button>
                    )}
                </div>

                {properties.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        {can.create
                            ? 'No properties yet. Add your first property to start adding units and tenants.'
                            : 'No properties to show yet.'}
                    </p>
                ) : (
                    <table className="w-full text-left text-sm">
                        <thead className="border-b text-muted-foreground">
                            <tr>
                                <th className="py-2 font-medium">Name</th>
                                <th className="py-2 font-medium">Type</th>
                                <th className="py-2 font-medium">Units</th>
                            </tr>
                        </thead>
                        <tbody>
                            {properties.map((property) => (
                                <tr key={property.id} className="border-b">
                                    <td className="py-2">
                                        <Link
                                            href={show(property.id)}
                                            className="font-medium hover:underline"
                                        >
                                            {property.name}
                                        </Link>
                                        <div className="text-muted-foreground">
                                            {property.address}
                                        </div>
                                    </td>
                                    <td className="py-2">
                                        {property.type_label}
                                    </td>
                                    <td className="py-2">
                                        {property.units_count}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                )}
            </div>
        </>
    );
}

PropertiesIndex.layout = {
    breadcrumbs: [{ title: 'Properties', href: index() }],
};
```

Replace `resources/js/pages/properties/show.tsx` with:

```tsx
import { Form, Head, Link } from '@inertiajs/react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { create as createLease } from '@/routes/leases';
import { edit, index } from '@/routes/properties';
import { store as storeUnit } from '@/routes/properties/units';
import { edit as editUnit } from '@/routes/units';
import type { PropertyDetail, UnitRow } from '@/types';

type Props = {
    property: PropertyDetail;
    units: UnitRow[];
    can: { update: boolean; manage_units: boolean; create_lease: boolean };
};

export default function PropertiesShow({ property, units, can }: Props) {
    return (
        <>
            <Head title={property.name} />
            <div className="space-y-6 p-4">
                <div className="flex items-start justify-between gap-4">
                    <Heading
                        title={property.name}
                        description={`${property.type_label} · ${property.address}`}
                    />
                    {can.update && (
                        <Button variant="outline" asChild>
                            <Link href={edit(property.id)}>Edit</Link>
                        </Button>
                    )}
                </div>

                <section className="space-y-4">
                    <h2 className="text-lg font-semibold">Units</h2>
                    {units.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            No units yet.
                        </p>
                    ) : (
                        <table className="w-full text-left text-sm">
                            <thead className="border-b text-muted-foreground">
                                <tr>
                                    <th className="py-2 font-medium">Unit</th>
                                    <th className="py-2 font-medium">
                                        Occupancy
                                    </th>
                                    <th className="py-2 font-medium" />
                                </tr>
                            </thead>
                            <tbody>
                                {units.map((unit) => (
                                    <tr key={unit.id} className="border-b">
                                        <td className="py-2 font-medium">
                                            {unit.label}
                                        </td>
                                        <td className="py-2">
                                            {unit.occupied ? (
                                                <Badge>
                                                    {unit.tenant_name}
                                                </Badge>
                                            ) : can.create_lease ? (
                                                <Link
                                                    href={createLease({
                                                        query: {
                                                            unit_id: unit.id,
                                                        },
                                                    })}
                                                    className="text-sm hover:underline"
                                                >
                                                    Vacant · add lease
                                                </Link>
                                            ) : (
                                                <span className="text-sm text-muted-foreground">
                                                    Vacant
                                                </span>
                                            )}
                                        </td>
                                        <td className="py-2 text-right">
                                            {can.manage_units && (
                                                <Link
                                                    href={editUnit(unit.id)}
                                                    className="text-sm hover:underline"
                                                >
                                                    Edit
                                                </Link>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    )}

                    {can.manage_units && (
                        <Form
                            {...storeUnit.form(property.id)}
                            resetOnSuccess
                            className="flex max-w-md items-start gap-2"
                        >
                            {({ processing, errors }) => (
                                <>
                                    <div className="flex-1 space-y-1">
                                        <Input
                                            name="label"
                                            required
                                            placeholder="Flat 2B"
                                            aria-label="Unit label"
                                        />
                                        <InputError message={errors.label} />
                                    </div>
                                    <Button disabled={processing}>
                                        Add unit
                                    </Button>
                                </>
                            )}
                        </Form>
                    )}
                </section>
            </div>
        </>
    );
}

PropertiesShow.layout = {
    breadcrumbs: [{ title: 'Properties', href: index() }],
};
```

In `resources/js/pages/properties/edit.tsx` replace:

```tsx
type Props = { property: PropertyDetail; types: Option[] };

export default function PropertiesEdit({ property, types }: Props) {
```

with:

```tsx
type Props = {
    property: PropertyDetail;
    types: Option[];
    can: { delete: boolean };
};

export default function PropertiesEdit({ property, types, can }: Props) {
```

and replace:

```tsx
                <div className="space-y-2 border-t pt-6">
                    <ConfirmAction
                        form={destroy.form(property.id)}
                        triggerLabel="Delete property"
                        title="Delete property?"
                        description={`This permanently deletes ${property.name}. This cannot be undone.`}
                        confirmLabel="Delete property"
                        testId="delete-property"
                    />
                    <InputError message={errors.property} />
                </div>
```

with:

```tsx
                {can.delete && (
                    <div className="space-y-2 border-t pt-6">
                        <ConfirmAction
                            form={destroy.form(property.id)}
                            triggerLabel="Delete property"
                            title="Delete property?"
                            description={`This permanently deletes ${property.name}. This cannot be undone.`}
                            confirmLabel="Delete property"
                            testId="delete-property"
                        />
                        <InputError message={errors.property} />
                    </div>
                )}
```

In `resources/js/pages/units/edit.tsx` replace:

```tsx
type Props = {
    unit: { id: number; label: string };
    property: { id: number; name: string };
};

export default function UnitsEdit({ unit, property }: Props) {
```

with:

```tsx
type Props = {
    unit: { id: number; label: string };
    property: { id: number; name: string };
    can: { delete: boolean };
};

export default function UnitsEdit({ unit, property, can }: Props) {
```

and replace:

```tsx
                <div className="space-y-2 border-t pt-6">
                    <ConfirmAction
                        form={destroy.form(unit.id)}
                        triggerLabel="Delete unit"
                        title="Delete unit?"
                        description={`This permanently deletes unit ${unit.label}. This cannot be undone.`}
                        confirmLabel="Delete unit"
                        testId="delete-unit"
                    />
                    <InputError message={errors.unit} />
                </div>
```

with:

```tsx
                {can.delete && (
                    <div className="space-y-2 border-t pt-6">
                        <ConfirmAction
                            form={destroy.form(unit.id)}
                            triggerLabel="Delete unit"
                            title="Delete unit?"
                            description={`This permanently deletes unit ${unit.label}. This cannot be undone.`}
                            confirmLabel="Delete unit"
                            testId="delete-unit"
                        />
                        <InputError message={errors.unit} />
                    </div>
                )}
```

- [ ] **Step 6: Run tests to verify they pass**

Run: `php artisan test tests/Feature/Portfolio && php artisan test`
Expected: PASS (existing owner tests in `PropertyTest`/`UnitTest`, including `test_view_any_requires_owner_of_current_landlord`, still pass).

- [ ] **Step 7: Commit**

```bash
composer lint && composer test
npm run check:fix && npm run build && npm run types:check
git add -A
git commit -m "feat(portfolio): scope-aware property and unit access for managers with audit and can props"
```

---

### Task 5: Scope-aware tenants and leases, `can_manage`, manager audit

**Files:**
- Modify: `app/Modules/Tenancy/Policies/TenantPolicy.php`, `app/Modules/Tenancy/Policies/LeasePolicy.php`, `app/Modules/Tenancy/Http/Controllers/TenantController.php`, `app/Modules/Tenancy/Http/Controllers/LeaseController.php`, `resources/js/types/portfolio.ts`, `resources/js/pages/tenants/index.tsx`, `resources/js/pages/tenants/show.tsx`, `resources/js/pages/tenants/edit.tsx`
- Test: `tests/Feature/Tenancy/ManagerTenancyAccessTest.php`

**Interfaces:**
- Consumes: `LandlordAccess::forUser()/forUserOrFail()/isOwner()`, `AccessScope::grants()/includes()`, `Tenant::visibleTo()/isVisibleTo()`, `Lease::visibleTo()`, `Unit::visibleTo()`, `UnitOccupancy`, `ManagerAudit::record()`, `LeaseStatus::label()`.
- Produces:
  - `TenantPolicy`: `viewAny` = `tenants.view`; `create` = `tenants.create`; `view` = `tenants.view` + visible; `update` = `tenants.edit` + visible; `delete` = owner only
  - `LeasePolicy`: `create` = `tenants.view` + `leases.manage`; `update(Lease)` = `leases.manage` + `includes(lease.landlord_id, lease.unit.property_id)`
  - `tenants.store` sets `tenants.created_by_user_id` to the acting user
  - `leases.store` looks up unit and tenant with `visibleTo()` (404 outside scope); `leases.create` lists only visible units and tenants
  - Audit actions `tenant.created`, `tenant.updated`, `lease.created`, `lease.ended`
  - Inertia props: `tenants/index` `can: {create: bool}`; `tenants/show` `can: {update: bool, create_lease: bool}` (`create_lease` = `Gate::allows('create', Lease::class)`) and lease rows `can_manage: bool`; `tenants/edit` `can: {delete: bool}`; TS `LeaseRow.can_manage: boolean`

- [ ] **Step 1: Write failing tests**

`tests/Feature/Tenancy/ManagerTenancyAccessTest.php`:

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
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\CreatesLandlords;
use Tests\Concerns\CreatesManagers;
use Tests\TestCase;

class ManagerTenancyAccessTest extends TestCase
{
    use CreatesLandlords, CreatesManagers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-15 10:00:00', 'Africa/Lagos'));
    }

    /**
     * @return array{Landlord, Unit, Unit}
     */
    private function portfolio(): array
    {
        $landlord = $this->createLandlord();

        return [
            $landlord,
            Unit::factory()->for(Property::factory()->for($landlord))->create(['label' => 'A1']),
            Unit::factory()->for(Property::factory()->for($landlord))->create(['label' => 'B1']),
        ];
    }

    /**
     * Manager scoped to the property of $unit.
     *
     * @param  list<LandlordPermission>  $permissions
     */
    private function selectedManager(Landlord $landlord, Unit $unit, array $permissions): User
    {
        return $this->createManager($landlord, ManagerScope::Selected, $permissions, [$unit->property])->manager;
    }

    public function test_selected_manager_sees_only_tenants_leased_in_scope_or_created_by_them(): void
    {
        [$landlord, $unitA, $unitB] = $this->portfolio();
        $manager = $this->selectedManager($landlord, $unitA, [LandlordPermission::TenantsView]);
        $inA = Tenant::factory()->for($landlord)->create(['name' => 'Ada']);
        Lease::factory()->for($unitA)->for($inA)->create();
        $inB = Tenant::factory()->for($landlord)->create(['name' => 'Bola']);
        Lease::factory()->for($unitB)->for($inB)->create();
        $mine = Tenant::factory()->for($landlord)->create(['name' => 'Chidi', 'created_by_user_id' => $manager->id]);

        $this->actingAs($manager)->get(route('tenants.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('tenants', 2)
                ->where('tenants.0.name', 'Ada')
                ->where('tenants.1.name', 'Chidi')
                ->where('can.create', false));
        $this->actingAs($manager)->get(route('tenants.show', $inA))->assertOk();
        $this->actingAs($manager)->get(route('tenants.show', $mine))->assertOk();
        $this->actingAs($manager)->get(route('tenants.show', $inB))->assertForbidden();
    }

    public function test_tenants_view_is_required_to_list_tenants(): void
    {
        [$landlord, $unitA] = $this->portfolio();
        $manager = $this->selectedManager($landlord, $unitA, []);

        $this->actingAs($manager)->get(route('tenants.index'))->assertForbidden();
    }

    public function test_manager_with_tenants_create_records_the_creator_and_is_audited(): void
    {
        [$landlord, $unitA] = $this->portfolio();
        $manager = $this->selectedManager($landlord, $unitA, [LandlordPermission::TenantsView, LandlordPermission::TenantsCreate]);

        $this->actingAs($manager)->post(route('tenants.store'), ['name' => 'Dayo', 'phone' => '0803 555 0000'])
            ->assertRedirect();

        $tenant = Tenant::query()->where('name', 'Dayo')->firstOrFail();
        $this->assertSame($manager->id, $tenant->created_by_user_id);
        $this->assertSame($landlord->id, $tenant->landlord_id);
        $this->actingAs($manager)->get(route('tenants.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('tenants', 1)->where('can.create', true));

        $log = AuditLog::query()->where('action', 'tenant.created')->firstOrFail();
        $this->assertSame($manager->id, $log->actor_user_id);
        $this->assertSame($landlord->id, $log->landlord_id);
        $this->assertSame($tenant->id, $log->subject_id);
        $this->assertSame('+2348035550000', $log->after['phone'] ?? null);
    }

    public function test_writes_need_their_permission_and_delete_is_owner_only(): void
    {
        [$landlord, $unitA] = $this->portfolio();
        $viewer = $this->selectedManager($landlord, $unitA, [LandlordPermission::TenantsView]);
        $tenant = Tenant::factory()->for($landlord)->create(['created_by_user_id' => $viewer->id]);

        $this->actingAs($viewer)->post(route('tenants.store'), ['name' => '', 'phone' => 'bad'])->assertForbidden();
        $this->actingAs($viewer)->put(route('tenants.update', $tenant), ['name' => '', 'phone' => 'bad'])->assertForbidden();
        $this->actingAs($viewer)->get(route('tenants.show', $tenant))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.update', false)->where('can.create_lease', false));

        $editor = $this->createManager($landlord, ManagerScope::All, LandlordPermission::assignable())->manager;
        $this->actingAs($editor)->put(route('tenants.update', $tenant), ['name' => 'Renamed', 'phone' => $tenant->phone])
            ->assertRedirect(route('tenants.show', $tenant));
        $this->actingAs($editor)->get(route('tenants.edit', $tenant))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.delete', false));
        $this->actingAs($editor)->delete(route('tenants.destroy', $tenant))->assertForbidden();

        $this->assertModelExists($tenant);
        $this->assertSame(1, AuditLog::query()->where('action', 'tenant.updated')->count());
    }

    public function test_lease_manager_is_limited_to_units_and_tenants_in_scope(): void
    {
        [$landlord, $unitA, $unitB] = $this->portfolio();
        $manager = $this->selectedManager($landlord, $unitA, [LandlordPermission::TenantsView, LandlordPermission::LeasesManage]);
        $pastInA = Tenant::factory()->for($landlord)->create();
        Lease::factory()->for($unitA)->for($pastInA)->create([
            'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'status' => LeaseStatus::Ended,
        ]);
        $outside = Tenant::factory()->for($landlord)->create();
        $mine = Tenant::factory()->for($landlord)->create(['created_by_user_id' => $manager->id]);
        $payload = fn (Unit $unit, Tenant $tenant) => [
            'unit_id' => $unit->id, 'tenant_id' => $tenant->id, 'starts_on' => '2027-02-01',
            'ends_on' => '2028-01-31', 'period' => 'annual', 'rent' => '1,000,000',
        ];

        $this->actingAs($manager)->get(route('leases.create'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('units', 1)
                ->where('units.0.id', $unitA->id)
                ->has('tenants', 2));
        $this->actingAs($manager)->post(route('leases.store'), $payload($unitB, $mine))->assertNotFound();
        $this->actingAs($manager)->post(route('leases.store'), $payload($unitA, $outside))->assertNotFound();
        $this->actingAs($manager)->post(route('leases.store'), $payload($unitA, $mine))
            ->assertRedirect(route('tenants.show', $mine));

        $log = AuditLog::query()->where('action', 'lease.created')->firstOrFail();
        $this->assertSame($manager->id, $log->actor_user_id);
        $this->assertSame($landlord->id, $log->landlord_id);
        $this->assertSame($unitA->id, $log->after['unit_id'] ?? null);
    }

    public function test_lease_creation_also_needs_tenants_view(): void
    {
        [$landlord, $unitA] = $this->portfolio();
        $manager = $this->selectedManager($landlord, $unitA, [LandlordPermission::LeasesManage]);

        $this->actingAs($manager)->get(route('leases.create'))->assertForbidden();
        $this->actingAs($manager)->post(route('leases.store'), ['unit_id' => 'x'])->assertForbidden();
    }

    public function test_manager_can_end_leases_only_in_scope(): void
    {
        [$landlord, $unitA, $unitB] = $this->portfolio();
        $leaseA = Lease::factory()->for($unitA)->create();
        $leaseB = Lease::factory()->for($unitB)->create();
        $manager = $this->selectedManager($landlord, $unitA, [LandlordPermission::LeasesManage]);

        $this->actingAs($manager)->post(route('leases.end', $leaseB))->assertForbidden();
        $this->actingAs($manager)->post(route('leases.end', $leaseA))->assertRedirect();

        $this->assertSame(LeaseStatus::Ended, $leaseA->fresh()?->status);
        $this->assertSame(LeaseStatus::Active, $leaseB->fresh()?->status);
        $log = AuditLog::query()->where('action', 'lease.ended')->firstOrFail();
        $this->assertSame(['status' => 'active'], $log->before);
        $this->assertSame(['status' => 'ended'], $log->after);
    }

    public function test_tenant_page_lists_only_leases_in_scope_with_manage_flags(): void
    {
        [$landlord, $unitA, $unitB] = $this->portfolio();
        $tenant = Tenant::factory()->for($landlord)->create();
        Lease::factory()->for($unitA)->for($tenant)->create([
            'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'status' => LeaseStatus::Ended,
        ]);
        Lease::factory()->for($unitB)->for($tenant)->create();
        $manager = $this->selectedManager($landlord, $unitA, [LandlordPermission::TenantsView, LandlordPermission::LeasesManage]);

        $this->actingAs($manager)->get(route('tenants.show', $tenant))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('leases', 1)
                ->where('leases.0.unit_label', 'A1')
                ->where('leases.0.status_label', 'Ended')
                ->where('leases.0.can_end', false)
                ->where('leases.0.can_manage', true)
                ->where('can.create_lease', true));

        $this->actingAs($landlord->owner)->get(route('tenants.show', $tenant))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('leases', 2)
                ->where('leases.0.can_manage', true)
                ->where('leases.1.can_manage', true)
                ->where('can.update', true));
    }

    public function test_owner_tenant_pages_expose_all_actions(): void
    {
        [$landlord] = $this->portfolio();
        $tenant = Tenant::factory()->for($landlord)->create();

        $this->actingAs($landlord->owner)->get(route('tenants.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.create', true));
        $this->actingAs($landlord->owner)->get(route('tenants.edit', $tenant))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.delete', true));
        $this->assertDatabaseCount('audit_logs', 0);
    }
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test tests/Feature/Tenancy/ManagerTenancyAccessTest.php`
Expected: FAIL: managers see every tenant of the landlord (no visibility scope), `can` props and `can_manage` missing, no `created_by_user_id`, no audit rows.

- [ ] **Step 3: Policies**

Replace `app/Modules/Tenancy/Policies/TenantPolicy.php` with:

```php
<?php

namespace App\Modules\Tenancy\Policies;

use App\Models\User;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Tenancy\Models\Tenant;

class TenantPolicy
{
    public function __construct(private readonly LandlordAccess $access) {}

    public function viewAny(User $user): bool
    {
        return $this->grants($user, LandlordPermission::TenantsView);
    }

    public function create(User $user): bool
    {
        return $this->grants($user, LandlordPermission::TenantsCreate);
    }

    public function view(User $user, Tenant $tenant): bool
    {
        return $this->grantsOn($user, $tenant, LandlordPermission::TenantsView);
    }

    public function update(User $user, Tenant $tenant): bool
    {
        return $this->grantsOn($user, $tenant, LandlordPermission::TenantsEdit);
    }

    public function delete(User $user, Tenant $tenant): bool
    {
        return $this->access->isOwner($user, $tenant->landlord_id);
    }

    private function grants(User $user, LandlordPermission $permission): bool
    {
        return $this->access->forUser($user)?->grants($permission) ?? false;
    }

    private function grantsOn(User $user, Tenant $tenant, LandlordPermission $permission): bool
    {
        $scope = $this->access->forUser($user);

        return $scope !== null && $scope->grants($permission) && $tenant->isVisibleTo($scope);
    }
}
```

Replace `app/Modules/Tenancy/Policies/LeasePolicy.php` with:

```php
<?php

namespace App\Modules\Tenancy\Policies;

use App\Models\User;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Tenancy\Models\Lease;

class LeasePolicy
{
    public function __construct(private readonly LandlordAccess $access) {}

    /**
     * Choosing a tenant for a lease means seeing tenants, so tenants.view is required too.
     */
    public function create(User $user): bool
    {
        $scope = $this->access->forUser($user);

        return $scope !== null
            && $scope->grants(LandlordPermission::TenantsView)
            && $scope->grants(LandlordPermission::LeasesManage);
    }

    public function update(User $user, Lease $lease): bool
    {
        $scope = $this->access->forUser($user);

        return $scope !== null
            && $scope->grants(LandlordPermission::LeasesManage)
            && $scope->includes($lease->landlord_id, $lease->unit->property_id);
    }
}
```

- [ ] **Step 4: Controllers**

Replace `app/Modules/Tenancy/Http/Controllers/TenantController.php` with:

```php
<?php

namespace App\Modules\Tenancy\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Portfolio\Access\AccessScope;
use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Access\ManagerAudit;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Http\Requests\TenantRequest;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class TenantController extends Controller
{
    public function __construct(
        private readonly CurrentLandlord $current,
        private readonly LandlordAccess $access,
        private readonly ManagerAudit $audit,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Tenant::class);

        $scope = $this->scope($request);

        $tenants = Tenant::query()
            ->visibleTo($scope)
            ->orderBy('name')
            ->get()
            ->map(fn (Tenant $tenant) => [
                'id' => $tenant->id,
                'name' => $tenant->name,
                'phone' => $tenant->phone,
                'has_account' => ! $tenant->isOffline(),
            ]);

        return Inertia::render('tenants/index', [
            'tenants' => $tenants,
            'can' => ['create' => $scope->grants(LandlordPermission::TenantsCreate)],
        ]);
    }

    public function create(): Response
    {
        Gate::authorize('create', Tenant::class);

        return Inertia::render('tenants/create');
    }

    public function store(TenantRequest $request): RedirectResponse
    {
        Gate::authorize('create', Tenant::class);

        $user = $this->user($request);
        $tenant = new Tenant($request->validated());
        $tenant->forceFill([
            'landlord_id' => $this->current->get()->id,
            'created_by_user_id' => $user->id,
        ]);
        $tenant->save();

        $this->audit->record($user, 'tenant.created', $tenant, after: $this->auditable($tenant));

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Tenant added.']);

        return to_route('tenants.show', $tenant);
    }

    public function show(Request $request, Tenant $tenant): Response
    {
        Gate::authorize('view', $tenant);

        $scope = $this->scope($request);

        return Inertia::render('tenants/show', [
            'tenant' => $this->detail($tenant),
            'leases' => Lease::query()
                ->visibleTo($scope)
                ->where('leases.tenant_id', $tenant->id)
                ->with('unit.property')
                ->orderByDesc('starts_on')
                ->get()
                ->map(fn (Lease $lease) => [
                    'id' => $lease->id,
                    'unit_label' => $lease->unit->label,
                    'property_name' => $lease->unit->property->name,
                    'starts_on' => $lease->starts_on->toDateString(),
                    'ends_on' => $lease->ends_on->toDateString(),
                    'period_label' => $lease->period->label(),
                    'rent' => $lease->rent,
                    'status' => $lease->status->value,
                    'status_label' => $lease->status->label(),
                    'can_end' => $lease->status !== LeaseStatus::Ended,
                    'can_manage' => Gate::allows('update', $lease),
                ]),
            'can' => [
                'update' => Gate::allows('update', $tenant),
                'create_lease' => Gate::allows('create', Lease::class),
            ],
        ]);
    }

    public function edit(Tenant $tenant): Response
    {
        Gate::authorize('update', $tenant);

        return Inertia::render('tenants/edit', [
            'tenant' => $this->detail($tenant),
            'can' => ['delete' => Gate::allows('delete', $tenant)],
        ]);
    }

    public function update(TenantRequest $request, Tenant $tenant): RedirectResponse
    {
        Gate::authorize('update', $tenant);

        $before = $this->auditable($tenant);
        $tenant->update($request->validated());

        $this->audit->record($this->user($request), 'tenant.updated', $tenant, $before, $this->auditable($tenant));

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Tenant updated.']);

        return to_route('tenants.show', $tenant);
    }

    public function destroy(Tenant $tenant): RedirectResponse
    {
        Gate::authorize('delete', $tenant);

        if ($tenant->leases()->exists()) {
            return back()->withErrors(['tenant' => 'This tenant has lease history and cannot be deleted.']);
        }

        try {
            $tenant->delete();
        } catch (Throwable $e) {
            if (! $e instanceof QueryException || $e->getCode() !== '23503') {
                throw $e;
            }

            return back()->withErrors(['tenant' => 'This tenant has lease history and cannot be deleted.']);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Tenant deleted.']);

        return to_route('tenants.index');
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }

    private function scope(Request $request): AccessScope
    {
        return $this->access->forUserOrFail($this->user($request));
    }

    /**
     * @return array{id: int, name: string, phone: string, email: string|null, has_account: bool}
     */
    private function detail(Tenant $tenant): array
    {
        return [
            'id' => $tenant->id,
            'name' => $tenant->name,
            'phone' => $tenant->phone,
            'email' => $tenant->email,
            'has_account' => ! $tenant->isOffline(),
        ];
    }

    /**
     * @return array{name: string, phone: string, email: string|null}
     */
    private function auditable(Tenant $tenant): array
    {
        return ['name' => $tenant->name, 'phone' => $tenant->phone, 'email' => $tenant->email];
    }
}
```

Replace `app/Modules/Tenancy/Http/Controllers/LeaseController.php` with:

```php
<?php

namespace App\Modules\Tenancy\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Portfolio\Access\AccessScope;
use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Access\ManagerAudit;
use App\Modules\Portfolio\Contracts\UnitOccupancy;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Actions\CreateLease;
use App\Modules\Tenancy\Actions\EndLease;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Exceptions\LeaseOverlapException;
use App\Modules\Tenancy\Http\Requests\LeaseRequest;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use LogicException;

class LeaseController extends Controller
{
    public function __construct(
        private readonly CurrentLandlord $current,
        private readonly LandlordAccess $access,
        private readonly ManagerAudit $audit,
    ) {}

    public function create(Request $request, UnitOccupancy $occupancy): Response
    {
        Gate::authorize('create', Lease::class);

        $scope = $this->scope($request);

        $unitModels = Unit::query()
            ->visibleTo($scope)
            ->with('property')
            ->get()
            ->sortBy(fn (Unit $unit) => $unit->property->name.' '.$unit->label)
            ->values();
        $occupants = $occupancy->occupants($unitModels->map(fn (Unit $unit) => $unit->id)->all());
        $units = $unitModels->map(fn (Unit $unit) => [
            'id' => $unit->id,
            'label' => $unit->property->name.' · '.$unit->label,
            'occupied' => array_key_exists($unit->id, $occupants),
        ]);

        $tenants = Tenant::query()
            ->visibleTo($scope)
            ->orderBy('name')
            ->get(['tenants.id', 'tenants.name', 'tenants.phone'])
            ->map(fn (Tenant $tenant) => ['id' => $tenant->id, 'label' => "{$tenant->name} ({$tenant->phone})"]);

        return Inertia::render('leases/create', [
            'units' => $units,
            'tenants' => $tenants,
            'periods' => LeasePeriod::options(),
            'selectedUnitId' => $request->integer('unit_id') ?: null,
            'selectedTenantId' => $request->integer('tenant_id') ?: null,
        ]);
    }

    public function store(LeaseRequest $request, CreateLease $createLease): RedirectResponse
    {
        Gate::authorize('create', Lease::class);

        $scope = $this->scope($request);
        $landlord = $this->current->get();
        $data = $request->validated();

        $unit = Unit::query()->visibleTo($scope)->whereKey($data['unit_id'])->firstOrFail();
        $tenant = Tenant::query()->visibleTo($scope)->whereKey($data['tenant_id'])->firstOrFail();

        try {
            $lease = $createLease->handle(
                $unit,
                $tenant,
                CarbonImmutable::parse($data['starts_on']),
                CarbonImmutable::parse($data['ends_on']),
                LeasePeriod::from($data['period']),
                Money::fromDecimal($data['rent'], $landlord->currency),
            );
        } catch (LeaseOverlapException $e) {
            return back()->withErrors(['starts_on' => $e->getMessage()])->withInput();
        }

        $this->audit->record($this->user($request), 'lease.created', $lease, after: [
            'unit_id' => $unit->id,
            'tenant_id' => $tenant->id,
            'starts_on' => $lease->starts_on->toDateString(),
            'ends_on' => $lease->ends_on->toDateString(),
            'period' => $lease->period->value,
            'rent_amount' => $lease->rent->amount,
            'currency' => $lease->rent->currency,
        ]);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Lease created.']);

        return to_route('tenants.show', $tenant);
    }

    public function end(Request $request, Lease $lease, EndLease $endLease): RedirectResponse
    {
        Gate::authorize('update', $lease);

        $before = ['status' => $lease->status->value];

        try {
            $endLease->handle($lease);
        } catch (LogicException $e) {
            return back()->withErrors(['lease' => $e->getMessage()]);
        }

        $this->audit->record($this->user($request), 'lease.ended', $lease, $before, ['status' => $lease->status->value]);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Lease ended.']);

        return back();
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }

    private function scope(Request $request): AccessScope
    {
        return $this->access->forUserOrFail($this->user($request));
    }
}
```

- [ ] **Step 5: Frontend**

In `resources/js/types/portfolio.ts`, in `LeaseRow` replace:

```ts
    can_end: boolean;
```

with:

```ts
    can_end: boolean;
    can_manage: boolean;
```

In `resources/js/pages/tenants/index.tsx` replace:

```tsx
type Props = { tenants: TenantSummary[] };

export default function TenantsIndex({ tenants }: Props) {
```

with:

```tsx
type Props = { tenants: TenantSummary[]; can: { create: boolean } };

export default function TenantsIndex({ tenants, can }: Props) {
```

and replace:

```tsx
                    <Button asChild>
                        <Link href={create()}>Add tenant</Link>
                    </Button>
```

with:

```tsx
                    {can.create && (
                        <Button asChild>
                            <Link href={create()}>Add tenant</Link>
                        </Button>
                    )}
```

In `resources/js/pages/tenants/edit.tsx` replace:

```tsx
type Props = { tenant: TenantDetail };

export default function TenantsEdit({ tenant }: Props) {
```

with:

```tsx
type Props = { tenant: TenantDetail; can: { delete: boolean } };

export default function TenantsEdit({ tenant, can }: Props) {
```

and replace:

```tsx
                <div className="space-y-2 border-t pt-6">
                    <ConfirmAction
                        form={destroy.form(tenant.id)}
                        triggerLabel="Delete tenant"
                        title="Delete tenant?"
                        description={`This permanently deletes ${tenant.name}. This cannot be undone.`}
                        confirmLabel="Delete tenant"
                        testId="delete-tenant"
                    />
                    <InputError message={errors.tenant} />
                </div>
```

with:

```tsx
                {can.delete && (
                    <div className="space-y-2 border-t pt-6">
                        <ConfirmAction
                            form={destroy.form(tenant.id)}
                            triggerLabel="Delete tenant"
                            title="Delete tenant?"
                            description={`This permanently deletes ${tenant.name}. This cannot be undone.`}
                            confirmLabel="Delete tenant"
                            testId="delete-tenant"
                        />
                        <InputError message={errors.tenant} />
                    </div>
                )}
```

Replace `resources/js/pages/tenants/show.tsx` with:

```tsx
import { Head, Link, usePage } from '@inertiajs/react';
import ConfirmAction from '@/components/confirm-action';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatMoney } from '@/lib/money';
import { create as createLease, end } from '@/routes/leases';
import { edit, index } from '@/routes/tenants';
import type { LeaseRow, TenantDetail } from '@/types';

type Props = {
    tenant: TenantDetail;
    leases: LeaseRow[];
    can: { update: boolean; create_lease: boolean };
};

const statusVariant = {
    active: 'default',
    upcoming: 'secondary',
    ended: 'outline',
} as const;

export default function TenantsShow({ tenant, leases, can }: Props) {
    const { errors } = usePage().props;

    return (
        <>
            <Head title={tenant.name} />
            <div className="space-y-6 p-4">
                <div className="flex items-start justify-between gap-4">
                    <div className="space-y-2">
                        <Heading
                            title={tenant.name}
                            description={[tenant.phone, tenant.email]
                                .filter(Boolean)
                                .join(' · ')}
                        />
                        {tenant.has_account ? (
                            <Badge>On Ibudo</Badge>
                        ) : (
                            <Badge variant="outline">Offline</Badge>
                        )}
                    </div>
                    <div className="flex gap-2">
                        {can.create_lease && (
                            <Button asChild>
                                <Link
                                    href={createLease({
                                        query: { tenant_id: tenant.id },
                                    })}
                                >
                                    New lease
                                </Link>
                            </Button>
                        )}
                        {can.update && (
                            <Button variant="outline" asChild>
                                <Link href={edit(tenant.id)}>Edit</Link>
                            </Button>
                        )}
                    </div>
                </div>

                <section className="space-y-4">
                    <h2 className="text-lg font-semibold">Leases</h2>
                    <InputError message={errors.lease} />
                    {leases.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            No leases yet.
                        </p>
                    ) : (
                        <table className="w-full text-left text-sm">
                            <thead className="border-b text-muted-foreground">
                                <tr>
                                    <th className="py-2 font-medium">Unit</th>
                                    <th className="py-2 font-medium">Period</th>
                                    <th className="py-2 font-medium">Rent</th>
                                    <th className="py-2 font-medium">Status</th>
                                    <th className="py-2 font-medium" />
                                </tr>
                            </thead>
                            <tbody>
                                {leases.map((lease) => (
                                    <tr key={lease.id} className="border-b">
                                        <td className="py-2">
                                            <div className="font-medium">
                                                {lease.unit_label}
                                            </div>
                                            <div className="text-muted-foreground">
                                                {lease.property_name}
                                            </div>
                                        </td>
                                        <td className="py-2">
                                            {lease.starts_on} to {lease.ends_on}
                                        </td>
                                        <td className="py-2">
                                            {formatMoney(lease.rent)}
                                            <div className="text-muted-foreground">
                                                {lease.period_label}
                                            </div>
                                        </td>
                                        <td className="py-2">
                                            <Badge
                                                variant={
                                                    statusVariant[lease.status]
                                                }
                                            >
                                                {lease.status_label}
                                            </Badge>
                                        </td>
                                        <td className="py-2 text-right">
                                            {lease.can_end &&
                                                lease.can_manage && (
                                                    <ConfirmAction
                                                        form={end.form(
                                                            lease.id,
                                                        )}
                                                        triggerLabel="End lease"
                                                        triggerSize="sm"
                                                        variant="outline"
                                                        title="End this lease?"
                                                        description={`Ends ${tenant.name}'s lease on ${lease.unit_label} (${lease.property_name}), scheduled to finish on ${lease.ends_on}. The unit becomes vacant today.`}
                                                        confirmLabel="End lease"
                                                        testId={`end-lease-${lease.id}`}
                                                    />
                                                )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    )}
                </section>
            </div>
        </>
    );
}

TenantsShow.layout = {
    breadcrumbs: [{ title: 'Tenants', href: index() }],
};
```

- [ ] **Step 6: Run tests to verify they pass**

Run: `php artisan test tests/Feature/Tenancy && php artisan test`
Expected: PASS (existing owner tests in `TenantTest`/`LeaseTest`, including `test_cannot_use_other_landlords_unit_or_tenant` (404) and `test_cannot_end_other_landlords_lease` (403), still pass).

- [ ] **Step 7: Commit**

```bash
composer lint && composer test
npm run check:fix && npm run build && npm run types:check
git add -A
git commit -m "feat(tenancy): scope-aware tenants and leases for managers with audit and can props"
```

---

### Task 6: Invites core (hashed tokens, SMS delivery, acceptance, handler registry)

**Files:**
- Create: `database/migrations/2026_12_08_000009_create_invites_table.php`, `app/Modules/Identity/Enums/InviteStatus.php`, `app/Modules/Identity/Models/Invite.php`, `database/factories/InviteFactory.php`, `app/Modules/Identity/Contracts/InviteHandler.php`, `app/Modules/Identity/Invites/InviteHandlers.php`, `app/Modules/Identity/Invites/InviteService.php`, `app/Modules/Identity/Invites/AcceptInvite.php`, `app/Modules/Identity/Invites/InviteUnavailableException.php`, `app/Modules/Identity/Invites/InvitePhoneMismatchException.php`, `tests/Fakes/FakeInviteHandler.php`
- Modify: `app/Modules/Identity/Enums/Role.php`, `app/Modules/Identity/IdentityServiceProvider.php`, `tests/Fakes/FakeSmsProvider.php`
- Test: `tests/Feature/Identity/InviteServiceTest.php`

**Interfaces:**
- Consumes: `SmsProvider::send()`, `Role`, `User::hasVerifiedPhone()`, `User::assignRole()/hasRole()`.
- Produces:
  - `invites` table: `id`, `inviter_user_id`, `landlord_id`, `phone` (E.164), `email` (nullable), `role`, `target_type` (nullable), `target_id` (nullable), `payload` jsonb (default `{}`), `token_hash` char(64) unique, `expires_at`, `accepted_at`, `accepted_user_id` (nullable FK users), `revoked_at`, timestamps
  - `Role::label(): string`, `Role::isInvitable(): bool` (manager, tenant)
  - `InviteStatus` cases `Pending`, `Accepted`, `Revoked`, `Expired`
  - `Invite` model: `const TARGET_TENANT = 'tenant'`, casts `role: Role`, `payload: array<string, mixed>`, dates; `inviter(): BelongsTo<User>`, scope `pending()`, `status(): InviteStatus`, `isPending(): bool`, `static hashToken(string $token): string` (SHA-256 hex)
  - `interface InviteHandler { describe(Invite $invite): string; accept(Invite $invite, User $user): void; }`
  - `InviteHandlers` (singleton): `register(Role $role, class-string<InviteHandler> $handler): void`, `for(Role $role): InviteHandler` (throws `LogicException` if none)
  - `InviteService`: `const TTL_DAYS = 7`, `const TOKEN_LENGTH = 48`, `create(User $inviter, int $landlordId, Role $role, string $phone, ?string $email = null, ?string $targetType = null, ?int $targetId = null, array<string, mixed> $payload = []): Invite` (revokes previous open invites first: for a target, every open invite of the same landlord/role/target whatever the phone; without a target, open invites of the same landlord/role/phone; sends SMS with `url('/invites/{token}')`), `resend(Invite $invite): Invite` (rotates token, resets expiry, sends SMS), `revoke(Invite $invite): void`, `findByToken(string $token): ?Invite`
  - `AcceptInvite::handle(Invite $invite, string $token, User $user): Invite` (re-checks the token hash under the row lock) (transactional, row-locked; idempotent for the same user; throws `InviteUnavailableException` (used/revoked/expired, non-invitable role `This invite cannot be accepted.`, or handler refusal) or `InvitePhoneMismatchException`; assigns the invited role if missing (the only place an invited role is granted); calls the role's handler; sets `accepted_at`/`accepted_user_id`)
  - `InviteUnavailableException::forStatus(InviteStatus): self` messages: `This invite has already been used.`, `This invite was cancelled.`, `This invite has expired. Ask for a new one.`; `InvitePhoneMismatchException` message `This invite was sent to a different phone number. Sign in with the number that received the SMS.`
  - SMS text: `"{inviter name} invited you to {handler description} on Ibudo. Open {url} within 7 days."`
  - Test helpers: `FakeSmsProvider::lastInviteTokenFor(string $phone): ?string`; `Tests\Fakes\FakeInviteHandler` (`describe()` returns `test the invite flow`, records `$accepted`, throws `InviteUnavailableException($failWith)` when `$failWith` set)

- [ ] **Step 1: Write failing tests**

Add to `tests/Fakes/FakeSmsProvider.php` (inside the class, after `lastCodeFor()`):

```php
    public function lastInviteTokenFor(string $phone): ?string
    {
        foreach (array_reverse($this->sent) as $sms) {
            if ($sms['to'] === $phone && preg_match('#/invites/([A-Za-z0-9]+)#', $sms['message'], $m) === 1) {
                return $m[1];
            }
        }

        return null;
    }
```

`tests/Fakes/FakeInviteHandler.php`:

```php
<?php

namespace Tests\Fakes;

use App\Models\User;
use App\Modules\Identity\Contracts\InviteHandler;
use App\Modules\Identity\Invites\InviteUnavailableException;
use App\Modules\Identity\Models\Invite;

final class FakeInviteHandler implements InviteHandler
{
    /** @var list<array{invite: int, user: int}> */
    public array $accepted = [];

    public ?string $failWith = null;

    public function describe(Invite $invite): string
    {
        return 'test the invite flow';
    }

    public function accept(Invite $invite, User $user): void
    {
        if ($this->failWith !== null) {
            throw new InviteUnavailableException($this->failWith);
        }

        $this->accepted[] = ['invite' => $invite->id, 'user' => $user->id];
    }
}
```

`tests/Feature/Identity/InviteServiceTest.php`:

```php
<?php

namespace Tests\Feature\Identity;

use App\Models\User;
use App\Modules\Identity\Enums\InviteStatus;
use App\Modules\Identity\Enums\Role;
use App\Modules\Identity\Invites\AcceptInvite;
use App\Modules\Identity\Invites\InviteHandlers;
use App\Modules\Identity\Invites\InvitePhoneMismatchException;
use App\Modules\Identity\Invites\InviteService;
use App\Modules\Identity\Invites\InviteUnavailableException;
use App\Modules\Identity\Models\Invite;
use App\Modules\Portfolio\Models\Landlord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Fakes\FakeInviteHandler;
use Tests\TestCase;

class InviteServiceTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '+2348061234567';

    private FakeInviteHandler $handler;

    protected function setUp(): void
    {
        parent::setUp();

        $this->handler = new FakeInviteHandler;
        $this->app->instance(FakeInviteHandler::class, $this->handler);
        app(InviteHandlers::class)->register(Role::Manager, FakeInviteHandler::class);
        $this->travelTo(Carbon::parse('2027-03-01 09:00:00', 'Africa/Lagos'));
    }

    private function invite(): Invite
    {
        $landlord = Landlord::factory()->create();

        return app(InviteService::class)->create($landlord->owner, $landlord->id, Role::Manager, self::PHONE);
    }

    public function test_create_stores_only_the_token_hash_and_sends_the_link_by_sms(): void
    {
        $invite = $this->invite();
        $token = $this->sms->lastInviteTokenFor(self::PHONE);

        $this->assertNotNull($token);
        $this->assertSame(48, strlen($token));
        $this->assertSame(hash('sha256', $token), $invite->token_hash);
        $this->assertStringNotContainsString($token, json_encode(DB::table('invites')->first(), JSON_THROW_ON_ERROR));
        $this->assertTrue($invite->expires_at->equalTo(now()->addDays(7)));
        $this->assertStringContainsString(
            "{$invite->inviter->name} invited you to test the invite flow on Ibudo.",
            $this->sms->sent[0]['message'],
        );
        $this->assertSame($invite->id, app(InviteService::class)->findByToken($token)?->id);
        $this->assertNull(app(InviteService::class)->findByToken('not-a-real-token'));
        $this->assertNull(app(InviteService::class)->findByToken(''));
    }

    public function test_reissuing_revokes_the_previous_open_invite(): void
    {
        $first = $this->invite();

        $second = app(InviteService::class)->create($first->inviter, $first->landlord_id, Role::Manager, self::PHONE);

        $this->assertSame(InviteStatus::Revoked, $first->fresh()?->status());
        $this->assertTrue($second->fresh()?->isPending());
    }

    public function test_resend_rotates_the_token_and_invalidates_the_old_one(): void
    {
        $invite = $this->invite();
        $old = (string) $this->sms->lastInviteTokenFor(self::PHONE);
        $this->travel(3)->days();

        app(InviteService::class)->resend($invite);
        $new = (string) $this->sms->lastInviteTokenFor(self::PHONE);

        $this->assertNotSame($old, $new);
        $this->assertNull(app(InviteService::class)->findByToken($old));
        $this->assertSame($invite->id, app(InviteService::class)->findByToken($new)?->id);
        $this->assertTrue($invite->fresh()?->expires_at->equalTo(now()->addDays(7)));
    }

    public function test_revoke_closes_an_open_invite(): void
    {
        $invite = $this->invite();

        app(InviteService::class)->revoke($invite);

        $this->assertSame(InviteStatus::Revoked, $invite->status());
    }

    public function test_only_manager_and_tenant_roles_can_be_invited(): void
    {
        $landlord = Landlord::factory()->create();

        $this->expectException(InvalidArgumentException::class);

        app(InviteService::class)->create($landlord->owner, $landlord->id, Role::Landlord, self::PHONE);
    }

    public function test_accept_requires_a_verified_phone_equal_to_the_invite_phone(): void
    {
        $invite = $this->invite();
        $other = User::factory()->create(['phone' => '+2348069999999']);
        $unverified = User::factory()->unverifiedPhone()->create(['phone' => self::PHONE]);

        foreach ([$other, $unverified] as $user) {
            try {
                app(AcceptInvite::class)->handle($invite, $user);
                $this->fail('Expected a phone mismatch.');
            } catch (InvitePhoneMismatchException $e) {
                $this->assertStringNotContainsString('1234567', $e->getMessage());
            }
        }

        $this->assertSame([], $this->handler->accepted);
        $this->assertTrue($invite->fresh()?->isPending());
    }

    public function test_accept_assigns_only_the_invited_role_and_is_idempotent(): void
    {
        $invite = $this->invite();
        $user = User::factory()->create(['phone' => self::PHONE]);

        app(AcceptInvite::class)->handle($invite, $user);
        app(AcceptInvite::class)->handle($invite, $user);

        $fresh = $invite->fresh();
        $this->assertSame(['manager'], $user->fresh()?->getRoleNames()->all());
        $this->assertCount(1, $this->handler->accepted);
        $this->assertSame(InviteStatus::Accepted, $fresh?->status());
        $this->assertSame($user->id, $fresh?->accepted_user_id);
    }

    public function test_used_expired_and_revoked_invites_cannot_be_accepted(): void
    {
        $user = User::factory()->create(['phone' => self::PHONE]);
        $used = Invite::factory()->accepted(User::factory()->create())->create(['phone' => self::PHONE]);
        $expired = Invite::factory()->expired()->create(['phone' => self::PHONE]);
        $revoked = Invite::factory()->revoked()->create(['phone' => self::PHONE]);

        foreach ([[$used, 'This invite has already been used.'], [$expired, 'This invite has expired. Ask for a new one.'], [$revoked, 'This invite was cancelled.']] as [$invite, $message]) {
            try {
                app(AcceptInvite::class)->handle($invite, $user);
                $this->fail('Expected the invite to be unavailable.');
            } catch (InviteUnavailableException $e) {
                $this->assertSame($message, $e->getMessage());
            }
        }

        $this->assertSame([], $this->handler->accepted);
    }

    public function test_invites_for_non_invitable_roles_are_refused(): void
    {
        $user = User::factory()->create(['phone' => self::PHONE]);
        $invite = Invite::factory()->create(['phone' => self::PHONE, 'role' => Role::Landlord]);

        try {
            app(AcceptInvite::class)->handle($invite, $user);
            $this->fail('Expected a non-invitable role to be refused.');
        } catch (InviteUnavailableException $e) {
            $this->assertSame('This invite cannot be accepted.', $e->getMessage());
        }

        $this->assertFalse($user->fresh()?->hasRole(Role::Landlord->value));
        $this->assertTrue($invite->fresh()?->isPending());
    }

    public function test_a_failing_handler_rolls_back_role_and_acceptance(): void
    {
        $invite = $this->invite();
        $user = User::factory()->create(['phone' => self::PHONE]);
        $this->handler->failWith = 'Nope.';

        try {
            app(AcceptInvite::class)->handle($invite, $user);
            $this->fail('Expected the handler to refuse.');
        } catch (InviteUnavailableException $e) {
            $this->assertSame('Nope.', $e->getMessage());
        }

        $this->assertFalse($user->fresh()?->hasRole(Role::Manager->value));
        $this->assertTrue($invite->fresh()?->isPending());
    }
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test tests/Feature/Identity/InviteServiceTest.php`
Expected: FAIL with `Interface "App\Modules\Identity\Contracts\InviteHandler" not found`.

- [ ] **Step 3: Migration, enums, model, factory**

`database/migrations/2026_12_08_000009_create_invites_table.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inviter_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('landlord_id')->constrained()->restrictOnDelete();
            $table->string('phone', 20);
            $table->string('email')->nullable();
            $table->string('role', 30);
            $table->string('target_type', 50)->nullable();
            $table->unsignedBigInteger('target_id')->nullable();
            $table->jsonb('payload')->default('{}');
            $table->char('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->foreignId('accepted_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['landlord_id', 'role']);
            $table->index(['target_type', 'target_id']);
            $table->index('phone');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invites');
    }
};
```

In `app/Modules/Identity/Enums/Role.php` add after `isStaff()`:

```php
    public function label(): string
    {
        return match ($this) {
            self::Landlord => 'Landlord',
            self::Manager => 'Manager',
            self::Tenant => 'Tenant',
            self::StaffSupport => 'Support staff',
            self::StaffFinance => 'Finance staff',
            self::StaffOps => 'Operations staff',
            self::SuperAdmin => 'Super admin',
        };
    }

    /**
     * Roles that can be granted through an invite link.
     */
    public function isInvitable(): bool
    {
        return $this === self::Manager || $this === self::Tenant;
    }
```

`app/Modules/Identity/Enums/InviteStatus.php`:

```php
<?php

namespace App\Modules\Identity\Enums;

enum InviteStatus: string
{
    case Pending = 'pending';
    case Accepted = 'accepted';
    case Revoked = 'revoked';
    case Expired = 'expired';
}
```

`app/Modules/Identity/Models/Invite.php`:

```php
<?php

namespace App\Modules\Identity\Models;

use App\Models\User;
use App\Modules\Identity\Enums\InviteStatus;
use App\Modules\Identity\Enums\Role;
use Carbon\CarbonImmutable;
use Database\Factories\InviteFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $inviter_user_id
 * @property int $landlord_id
 * @property string $phone
 * @property string|null $email
 * @property Role $role
 * @property string|null $target_type
 * @property int|null $target_id
 * @property array<string, mixed> $payload
 * @property string $token_hash
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $accepted_at
 * @property int|null $accepted_user_id
 * @property CarbonImmutable|null $revoked_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read User $inviter
 */
class Invite extends Model
{
    /** @use HasFactory<InviteFactory> */
    use HasFactory;

    public const TARGET_TENANT = 'tenant';

    /** @var list<string> */
    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'role' => Role::class,
            'payload' => 'array',
            'target_id' => 'integer',
            'expires_at' => 'datetime',
            'accepted_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    protected static function newFactory(): InviteFactory
    {
        return InviteFactory::new();
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'inviter_user_id');
    }

    /**
     * @param  Builder<Invite>  $query
     */
    public function scopePending(Builder $query): void
    {
        $query->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now());
    }

    public function status(): InviteStatus
    {
        return match (true) {
            $this->accepted_at !== null => InviteStatus::Accepted,
            $this->revoked_at !== null => InviteStatus::Revoked,
            $this->expires_at->isPast() => InviteStatus::Expired,
            default => InviteStatus::Pending,
        };
    }

    public function isPending(): bool
    {
        return $this->status() === InviteStatus::Pending;
    }
}
```

`database/factories/InviteFactory.php`:

```php
<?php

namespace Database\Factories;

use App\Models\User;
use App\Modules\Identity\Enums\Role;
use App\Modules\Identity\Models\Invite;
use App\Modules\Portfolio\Models\Landlord;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Invite>
 */
class InviteFactory extends Factory
{
    protected $model = Invite::class;

    public function definition(): array
    {
        return [
            'inviter_user_id' => User::factory(),
            'landlord_id' => Landlord::factory(),
            'phone' => '+234806'.fake()->unique()->numerify('#######'),
            'email' => null,
            'role' => Role::Manager,
            'target_type' => null,
            'target_id' => null,
            'payload' => [],
            'token_hash' => Invite::hashToken(Str::random(48)),
            'expires_at' => now()->addDays(7),
        ];
    }

    public function expired(): static
    {
        return $this->state(fn () => ['expires_at' => now()->subDay()]);
    }

    public function revoked(): static
    {
        return $this->state(fn () => ['revoked_at' => now()]);
    }

    public function accepted(User $user): static
    {
        return $this->state(fn () => ['accepted_at' => now(), 'accepted_user_id' => $user->id]);
    }
}
```

- [ ] **Step 4: Handler contract, registry, exceptions**

`app/Modules/Identity/Contracts/InviteHandler.php`:

```php
<?php

namespace App\Modules\Identity\Contracts;

use App\Models\User;
use App\Modules\Identity\Models\Invite;

/**
 * Role-specific invite behaviour, registered by the module that owns the role's data.
 */
interface InviteHandler
{
    /**
     * What accepting grants, completing "X invited you to ...", e.g. "help manage Ada Obi's properties".
     */
    public function describe(Invite $invite): string;

    /**
     * Apply the invite for $user. Runs inside the acceptance transaction with the invite row locked.
     * Throw InviteUnavailableException to refuse.
     */
    public function accept(Invite $invite, User $user): void;
}
```

`app/Modules/Identity/Invites/InviteHandlers.php`:

```php
<?php

namespace App\Modules\Identity\Invites;

use App\Modules\Identity\Contracts\InviteHandler;
use App\Modules\Identity\Enums\Role;
use Illuminate\Contracts\Container\Container;
use LogicException;

final class InviteHandlers
{
    /** @var array<string, class-string<InviteHandler>> */
    private array $handlers = [];

    public function __construct(private readonly Container $container) {}

    /**
     * @param  class-string<InviteHandler>  $handler
     */
    public function register(Role $role, string $handler): void
    {
        $this->handlers[$role->value] = $handler;
    }

    public function for(Role $role): InviteHandler
    {
        $class = $this->handlers[$role->value]
            ?? throw new LogicException("No invite handler is registered for role [{$role->value}].");

        return $this->container->make($class);
    }
}
```

`app/Modules/Identity/Invites/InviteUnavailableException.php`:

```php
<?php

namespace App\Modules\Identity\Invites;

use App\Modules\Identity\Enums\InviteStatus;
use RuntimeException;

class InviteUnavailableException extends RuntimeException
{
    public static function forStatus(InviteStatus $status): self
    {
        return new self(match ($status) {
            InviteStatus::Accepted => 'This invite has already been used.',
            InviteStatus::Revoked => 'This invite was cancelled.',
            InviteStatus::Expired => 'This invite has expired. Ask for a new one.',
            InviteStatus::Pending => 'This invite cannot be accepted.',
        });
    }
}
```

`app/Modules/Identity/Invites/InvitePhoneMismatchException.php`:

```php
<?php

namespace App\Modules\Identity\Invites;

use RuntimeException;

/**
 * Deliberately generic: never reveals the invited number.
 */
class InvitePhoneMismatchException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('This invite was sent to a different phone number. Sign in with the number that received the SMS.');
    }
}
```

In `app/Modules/Identity/IdentityServiceProvider.php` add `use App\Modules\Identity\Invites\InviteHandlers;` and add at the end of `register()`:

```php
        $this->app->singleton(InviteHandlers::class);
```

- [ ] **Step 5: InviteService and AcceptInvite**

`app/Modules/Identity/Invites/InviteService.php`:

```php
<?php

namespace App\Modules\Identity\Invites;

use App\Models\User;
use App\Modules\Identity\Contracts\SmsProvider;
use App\Modules\Identity\Enums\Role;
use App\Modules\Identity\Models\Invite;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

final class InviteService
{
    public const TTL_DAYS = 7;

    public const TOKEN_LENGTH = 48;

    public function __construct(
        private readonly SmsProvider $sms,
        private readonly InviteHandlers $handlers,
    ) {}

    /**
     * Issue a new invite and send its link by SMS. Open invites it supersedes are revoked first, so only
     * the newest link works: for a target (e.g. a tenant record) every open invite to that target whatever
     * phone it went to (the phone may have been corrected); without a target, open invites to the same phone.
     *
     * @param  array<string, mixed>  $payload
     */
    public function create(
        User $inviter,
        int $landlordId,
        Role $role,
        string $phone,
        ?string $email = null,
        ?string $targetType = null,
        ?int $targetId = null,
        array $payload = [],
    ): Invite {
        if (! $role->isInvitable()) {
            throw new InvalidArgumentException("Role [{$role->value}] cannot be invited.");
        }

        $token = Str::random(self::TOKEN_LENGTH);

        $invite = DB::transaction(function () use ($inviter, $landlordId, $role, $phone, $email, $targetType, $targetId, $payload, $token): Invite {
            Invite::query()
                ->where('landlord_id', $landlordId)
                ->where('role', $role->value)
                ->when(
                    $targetType !== null,
                    fn ($query) => $query->where('target_type', $targetType)->where('target_id', $targetId),
                    fn ($query) => $query->whereNull('target_type')->where('phone', $phone),
                )
                ->whereNull('accepted_at')
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now()]);

            $invite = new Invite;
            $invite->forceFill([
                'inviter_user_id' => $inviter->id,
                'landlord_id' => $landlordId,
                'phone' => $phone,
                'email' => $email,
                'role' => $role,
                'target_type' => $targetType,
                'target_id' => $targetId,
                'payload' => $payload,
                'token_hash' => Invite::hashToken($token),
                'expires_at' => now()->addDays(self::TTL_DAYS),
            ])->save();

            return $invite;
        });

        $this->deliver($invite, $token);

        return $invite;
    }

    /**
     * Rotate the token (the old link stops working), restart the 7-day window and send the SMS again.
     */
    public function resend(Invite $invite): Invite
    {
        if ($invite->accepted_at !== null || $invite->revoked_at !== null) {
            throw new LogicException('Only open invites can be resent.');
        }

        $token = Str::random(self::TOKEN_LENGTH);
        $invite->forceFill([
            'token_hash' => Invite::hashToken($token),
            'expires_at' => now()->addDays(self::TTL_DAYS),
        ])->save();

        $this->deliver($invite, $token);

        return $invite;
    }

    public function revoke(Invite $invite): void
    {
        Invite::query()
            ->whereKey($invite->id)
            ->whereNull('accepted_at')
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);

        $invite->refresh();
    }

    public function findByToken(string $token): ?Invite
    {
        if ($token === '' || strlen($token) > 128) {
            return null;
        }

        return Invite::query()->where('token_hash', Invite::hashToken($token))->first();
    }

    private function deliver(Invite $invite, string $token): void
    {
        $description = $this->handlers->for($invite->role)->describe($invite);
        $url = url('/invites/'.$token);

        $this->sms->send(
            $invite->phone,
            "{$invite->inviter->name} invited you to {$description} on Ibudo. Open {$url} within ".self::TTL_DAYS.' days.',
        );
    }
}
```

`app/Modules/Identity/Invites/AcceptInvite.php`:

```php
<?php

namespace App\Modules\Identity\Invites;

use App\Models\User;
use App\Modules\Identity\Enums\InviteStatus;
use App\Modules\Identity\Models\Invite;
use Illuminate\Support\Facades\DB;

final class AcceptInvite
{
    public function __construct(private readonly InviteHandlers $handlers) {}

    /**
     * @throws InviteUnavailableException
     * @throws InvitePhoneMismatchException
     */
    public function handle(Invite $invite, User $user): Invite
    {
        return DB::transaction(function () use ($invite, $user): Invite {
            $locked = Invite::query()->whereKey($invite->id)->lockForUpdate()->firstOrFail();

            if ($locked->accepted_at !== null) {
                if ($locked->accepted_user_id === $user->id) {
                    return $locked;
                }

                throw InviteUnavailableException::forStatus(InviteStatus::Accepted);
            }

            if (! $user->hasVerifiedPhone() || $user->phone !== $locked->phone) {
                throw new InvitePhoneMismatchException;
            }

            $status = $locked->status();
            if ($status !== InviteStatus::Pending) {
                throw InviteUnavailableException::forStatus($status);
            }

            if (! $locked->role->isInvitable()) {
                throw InviteUnavailableException::forStatus(InviteStatus::Pending);
            }

            if (! $user->hasRole($locked->role->value)) {
                $user->assignRole($locked->role->value);
            }

            $this->handlers->for($locked->role)->accept($locked, $user);

            $locked->forceFill(['accepted_at' => now(), 'accepted_user_id' => $user->id])->save();

            return $locked;
        });
    }
}
```

- [ ] **Step 6: Run tests to verify they pass**

Run: `php artisan test tests/Feature/Identity/InviteServiceTest.php && php artisan test`
Expected: PASS (`ModuleBoundaryTest` still passes: Identity only references Identity, `App\Models\User` and the factory namespace).

- [ ] **Step 7: Commit**

```bash
composer lint && composer test
git add -A
git commit -m "feat(identity): invites with hashed single-use tokens, SMS delivery and handler-based acceptance"
```

---

### Task 7: Invite acceptance pages and invite registration

**Files:**
- Create: `app/Modules/Identity/Http/Controllers/InviteController.php`, `app/Modules/Identity/Http/Controllers/InviteRegistrationController.php`, `resources/js/pages/auth/invite.tsx`, `resources/js/pages/auth/invite-register.tsx`
- Modify: `app/Modules/Identity/routes.php`
- Test: `tests/Feature/Identity/InviteAcceptanceTest.php`

**Interfaces:**
- Consumes: `InviteService::findByToken()`, `InviteHandlers::for()->describe()`, `AcceptInvite::handle()`, `InviteUnavailableException`, `InvitePhoneMismatchException`, `Invite::status()/isPending()`, `Role::label()`, `PhoneNumber::mask()`, `PasswordValidationRules`, `ProfileValidationRules`, `Registered` event (OTP listener), `User::switchRole()`.
- Produces:
  - `invites.show` GET `/invites/{token}` (`throttle:30,1`, guests and users) renders `auth/invite` with props `state: 'open'|'accepted'|'unavailable'|'invalid'`, `message: string|null`, `viewer: 'guest_new'|'guest_existing'|'unverified'|'mismatch'|'ready'|null`, `token: string`, `invite: {inviter_name, description, role_label, expires_on} | null` (never the invite phone); for guests and unverified users it stores the page as the intended URL
  - `invites.accept` POST `/invites/{token}/accept` (`auth`, `phone.verified`, `throttle:10,1`): on success switches active role to the invited role and redirects to `dashboard`; errors under key `invite`
  - `invites.register` GET `/invites/{token}/register` (`guest`, `throttle:30,1`) renders `auth/invite-register` with `token`, `maskedPhone`, `description`, `passwordRules`; redirects to `invites.show` when the invite is not open or the phone already has an account
  - `invites.register.store` POST `/invites/{token}/register` (`guest`, `throttle:6,1`): body `name`, `email` (optional), `password`, `password_confirmation`; creates the user with phone = invite phone and NO role (never landlord; `AcceptInvite` later grants only the invited role and the accept action makes it active), fires `Registered` (sends OTP), logs in, sets intended URL to `invites.show`, redirects to `phone.verification.notice`

- [ ] **Step 1: Write failing tests**

`tests/Feature/Identity/InviteAcceptanceTest.php`:

```php
<?php

namespace Tests\Feature\Identity;

use App\Models\User;
use App\Modules\Identity\Enums\Role;
use App\Modules\Identity\Invites\InviteHandlers;
use App\Modules\Identity\Invites\InviteService;
use App\Modules\Identity\Models\Invite;
use App\Modules\Portfolio\Models\Landlord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Fakes\FakeInviteHandler;
use Tests\TestCase;

class InviteAcceptanceTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '+2348061234567';

    private FakeInviteHandler $handler;

    protected function setUp(): void
    {
        parent::setUp();

        $this->handler = new FakeInviteHandler;
        $this->app->instance(FakeInviteHandler::class, $this->handler);
        app(InviteHandlers::class)->register(Role::Manager, FakeInviteHandler::class);
    }

    private function issue(): string
    {
        $landlord = Landlord::factory()->create();
        app(InviteService::class)->create($landlord->owner, $landlord->id, Role::Manager, self::PHONE);

        return (string) $this->sms->lastInviteTokenFor(self::PHONE);
    }

    public function test_guest_without_account_is_offered_invite_registration(): void
    {
        $token = $this->issue();

        $this->get(route('invites.show', $token))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('auth/invite')
                ->where('state', 'open')
                ->where('viewer', 'guest_new')
                ->where('invite.description', 'test the invite flow')
                ->where('invite.role_label', 'Manager')
                ->missing('invite.phone'));

        $this->get(route('invites.register', $token))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('auth/invite-register')
                ->where('maskedPhone', '+234806****567'));
    }

    public function test_invite_registration_grants_no_role_until_acceptance_and_requires_phone_verification(): void
    {
        $token = $this->issue();

        $this->post(route('invites.register.store', $token), [
            'name' => 'Musa Bello',
            'email' => '',
            'phone' => '+2348000000000',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertRedirect(route('phone.verification.notice'));

        $user = User::query()->where('phone', self::PHONE)->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseMissing('users', ['phone' => '+2348000000000']);
        $this->assertSame([], $user->getRoleNames()->all());
        $this->assertNull($user->activeRole());
        $this->assertFalse($user->hasVerifiedPhone());
        $this->assertDatabaseMissing('landlords', ['owner_user_id' => $user->id]);

        $this->post(route('invites.accept', $token))->assertRedirect(route('phone.verification.notice'));
        $this->assertSame([], $this->handler->accepted);

        $this->post(route('phone.verification.verify'), ['code' => (string) $this->sms->lastCodeFor(self::PHONE)])
            ->assertRedirect(route('invites.show', $token));
        $this->post(route('invites.accept', $token))->assertRedirect(route('dashboard'));

        $this->assertCount(1, $this->handler->accepted);
        $this->assertNotNull(Invite::query()->firstOrFail()->accepted_at);
        $accepted = User::query()->findOrFail($user->id);
        $this->assertSame(['manager'], $accepted->getRoleNames()->all());
        $this->assertSame(Role::Manager, $accepted->activeRole());
    }

    public function test_public_registration_still_creates_landlords(): void
    {
        $this->post(route('register.store'), [
            'name' => 'Land Lord',
            'phone' => '0803 111 2222',
            'email' => '',
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $user = User::query()->where('phone', '+2348031112222')->firstOrFail();
        $this->assertSame(['landlord'], $user->getRoleNames()->all());
    }

    public function test_invite_registration_is_refused_when_the_invite_is_closed_or_the_account_exists(): void
    {
        $token = $this->issue();
        Invite::query()->firstOrFail()->forceFill(['revoked_at' => now()])->save();

        $this->get(route('invites.register', $token))->assertRedirect(route('invites.show', $token));
        $this->post(route('invites.register.store', $token), [
            'name' => 'X', 'password' => 'password', 'password_confirmation' => 'password',
        ])->assertRedirect(route('invites.show', $token));
        $this->assertDatabaseMissing('users', ['phone' => self::PHONE]);

        $open = $this->issue();
        User::factory()->create(['phone' => self::PHONE]);
        $this->get(route('invites.register', $open))->assertRedirect(route('invites.show', $open));
        $this->assertGuest();
    }

    public function test_guest_with_existing_account_logs_in_and_returns_to_the_invite(): void
    {
        $token = $this->issue();
        $user = User::factory()->create(['phone' => self::PHONE]);
        $user->assignRole(Role::Tenant->value);
        $user->switchRole(Role::Tenant);

        $this->get(route('invites.show', $token))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('viewer', 'guest_existing'));
        $this->post(route('login.store'), ['phone' => '0806 123 4567', 'password' => 'password'])
            ->assertRedirect(route('invites.show', $token));
        $this->get(route('invites.show', $token))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('viewer', 'ready'));

        $this->post(route('invites.accept', $token))->assertRedirect(route('dashboard'));
        $this->post(route('invites.accept', $token))->assertRedirect(route('dashboard'));

        $fresh = User::query()->findOrFail($user->id);
        $this->assertEqualsCanonicalizing(['tenant', 'manager'], $fresh->getRoleNames()->all());
        $this->assertSame(Role::Manager, $fresh->activeRole());
        $this->assertCount(1, $this->handler->accepted);
        $this->get(route('invites.show', $token))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('state', 'accepted'));
    }

    public function test_unverified_user_is_sent_to_verification_first(): void
    {
        $token = $this->issue();
        $user = User::factory()->unverifiedPhone()->create(['phone' => self::PHONE]);

        $this->actingAs($user)->get(route('invites.show', $token))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('viewer', 'unverified'));
        $this->assertSame(route('invites.show', $token), session('url.intended'));
    }

    public function test_mismatched_phone_is_rejected_without_revealing_the_invited_number(): void
    {
        $token = $this->issue();
        $other = User::factory()->create(['phone' => '+2348069999999']);

        $this->actingAs($other)->get(route('invites.show', $token))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('viewer', 'mismatch')->missing('invite.phone'));

        $this->actingAs($other)->from(route('invites.show', $token))->post(route('invites.accept', $token))
            ->assertRedirect(route('invites.show', $token))
            ->assertSessionHasErrors(['invite' => 'This invite was sent to a different phone number. Sign in with the number that received the SMS.']);

        $this->assertSame([], $this->handler->accepted);
        $this->assertFalse($other->fresh()?->hasRole(Role::Manager->value));
    }

    public function test_closed_and_unknown_tokens_show_clear_errors(): void
    {
        $token = $this->issue();
        $invite = Invite::query()->firstOrFail();

        $this->get(route('invites.show', 'nope'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('state', 'invalid')->where('invite', null));

        $invite->forceFill(['revoked_at' => now()])->save();
        $this->get(route('invites.show', $token))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('state', 'unavailable')
                ->where('message', 'This invite was cancelled.'));

        $invite->forceFill(['revoked_at' => null, 'expires_at' => now()->subMinute()])->save();
        $this->get(route('invites.show', $token))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('message', 'This invite has expired. Ask for a new one.'));

        $user = User::factory()->create(['phone' => self::PHONE]);
        $this->actingAs($user)->from(route('invites.show', $token))->post(route('invites.accept', $token))
            ->assertSessionHasErrors(['invite' => 'This invite has expired. Ask for a new one.']);
        $this->actingAs($user)->post(route('invites.accept', 'nope'))->assertRedirect(route('invites.show', 'nope'));
    }
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test tests/Feature/Identity/InviteAcceptanceTest.php`
Expected: FAIL with `Route [invites.show] not defined.` (`test_public_registration_still_creates_landlords` passes: characterization).

- [ ] **Step 3: Routes and controllers**

In `app/Modules/Identity/routes.php` add the imports `use App\Modules\Identity\Http\Controllers\InviteController;` and `use App\Modules\Identity\Http\Controllers\InviteRegistrationController;`, and append:

```php
Route::get('invites/{token}', [InviteController::class, 'show'])
    ->middleware('throttle:30,1')
    ->name('invites.show');
Route::post('invites/{token}/accept', [InviteController::class, 'accept'])
    ->middleware(['auth', 'phone.verified', 'throttle:10,1'])
    ->name('invites.accept');

Route::middleware('guest')->group(function () {
    Route::get('invites/{token}/register', [InviteRegistrationController::class, 'create'])
        ->middleware('throttle:30,1')
        ->name('invites.register');
    Route::post('invites/{token}/register', [InviteRegistrationController::class, 'store'])
        ->middleware('throttle:6,1')
        ->name('invites.register.store');
});
```

`app/Modules/Identity/Http/Controllers/InviteController.php`:

```php
<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Identity\Invites\AcceptInvite;
use App\Modules\Identity\Invites\InviteHandlers;
use App\Modules\Identity\Invites\InvitePhoneMismatchException;
use App\Modules\Identity\Invites\InviteService;
use App\Modules\Identity\Invites\InviteUnavailableException;
use App\Modules\Identity\Models\Invite;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class InviteController extends Controller
{
    public function __construct(
        private readonly InviteService $invites,
        private readonly InviteHandlers $handlers,
    ) {}

    public function show(Request $request, string $token): Response
    {
        $invite = $this->invites->findByToken($token);
        $user = $request->user();

        if ($invite === null) {
            return $this->render($token, 'invalid', 'This invite link is not valid.', null, null);
        }

        if ($user instanceof User && $invite->accepted_at !== null && $invite->accepted_user_id === $user->id) {
            return $this->render($token, 'accepted', 'You have accepted this invite.', $invite, null);
        }

        if (! $invite->isPending()) {
            return $this->render($token, 'unavailable', InviteUnavailableException::forStatus($invite->status())->getMessage(), $invite, null);
        }

        if (! $user instanceof User) {
            redirect()->setIntendedUrl(route('invites.show', ['token' => $token]));
            $viewer = User::query()->where('phone', $invite->phone)->exists() ? 'guest_existing' : 'guest_new';
        } elseif (! $user->hasVerifiedPhone()) {
            redirect()->setIntendedUrl(route('invites.show', ['token' => $token]));
            $viewer = 'unverified';
        } else {
            $viewer = $user->phone === $invite->phone ? 'ready' : 'mismatch';
        }

        return $this->render($token, 'open', null, $invite, $viewer);
    }

    public function accept(Request $request, string $token, AcceptInvite $accept): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $invite = $this->invites->findByToken($token);

        if ($invite === null) {
            return to_route('invites.show', ['token' => $token]);
        }

        try {
            $accepted = $accept->handle($invite, $token, $user);
        } catch (InviteUnavailableException|InvitePhoneMismatchException $e) {
            return back()->withErrors(['invite' => $e->getMessage()]);
        }

        $user->switchRole($accepted->role);
        $request->session()->forget('url.intended');

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Invite accepted.']);

        return to_route('dashboard');
    }

    private function render(string $token, string $state, ?string $message, ?Invite $invite, ?string $viewer): Response
    {
        return Inertia::render('auth/invite', [
            'state' => $state,
            'message' => $message,
            'viewer' => $viewer,
            'token' => $token,
            'invite' => $invite === null ? null : [
                'inviter_name' => $invite->inviter->name,
                'description' => $this->handlers->for($invite->role)->describe($invite),
                'role_label' => $invite->role->label(),
                'expires_on' => $invite->expires_at->toDateString(),
            ],
        ]);
    }
}
```

`app/Modules/Identity/Http/Controllers/InviteRegistrationController.php`:

```php
<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Identity\Invites\InviteHandlers;
use App\Modules\Identity\Invites\InviteService;
use App\Modules\Identity\Models\Invite;
use App\Modules\Identity\Support\PhoneNumber;
use Illuminate\Auth\Events\Registered;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Registration for invitees whose phone has no account yet. The phone is fixed to the invite phone and
 * the account starts with no role: AcceptInvite grants the invited role (never landlord) once the phone
 * is verified. Public registration is unchanged.
 */
class InviteRegistrationController extends Controller
{
    use PasswordValidationRules, ProfileValidationRules;

    public function __construct(
        private readonly InviteService $invites,
        private readonly InviteHandlers $handlers,
    ) {}

    public function create(string $token): Response|RedirectResponse
    {
        $invite = $this->openInviteForNewUser($token);

        if ($invite === null) {
            return to_route('invites.show', ['token' => $token]);
        }

        return Inertia::render('auth/invite-register', [
            'token' => $token,
            'maskedPhone' => PhoneNumber::mask($invite->phone),
            'description' => $this->handlers->for($invite->role)->describe($invite),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]);
    }

    public function store(Request $request, string $token): RedirectResponse
    {
        $invite = $this->openInviteForNewUser($token);

        if ($invite === null) {
            return to_route('invites.show', ['token' => $token]);
        }

        $email = $request->input('email');
        $request->merge(['email' => is_string($email) && trim($email) !== '' ? Str::lower(trim($email)) : null]);

        $validated = $request->validate([
            ...$this->profileRules(),
            'password' => $this->passwordRules(),
        ]);

        try {
            $user = User::create([
                'name' => $validated['name'],
                'phone' => $invite->phone,
                'email' => $validated['email'] ?? null,
                'password' => $validated['password'],
            ]);
        } catch (UniqueConstraintViolationException) {
            return to_route('invites.show', ['token' => $token]);
        }

        event(new Registered($user));

        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put('url.intended', route('invites.show', ['token' => $token]));

        return to_route('phone.verification.notice');
    }

    private function openInviteForNewUser(string $token): ?Invite
    {
        $invite = $this->invites->findByToken($token);

        if ($invite === null || ! $invite->isPending() || User::query()->where('phone', $invite->phone)->exists()) {
            return null;
        }

        return $invite;
    }
}
```

- [ ] **Step 4: Pages**

`resources/js/pages/auth/invite.tsx`:

```tsx
import { Form, Head, Link } from '@inertiajs/react';
import InputError from '@/components/input-error';
import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { dashboard, home, login, logout } from '@/routes';
import { accept, register } from '@/routes/invites';
import { notice } from '@/routes/phone/verification';

type Viewer = 'guest_new' | 'guest_existing' | 'unverified' | 'mismatch' | 'ready';

type Props = {
    state: 'open' | 'accepted' | 'unavailable' | 'invalid';
    message: string | null;
    viewer: Viewer | null;
    token: string;
    invite: {
        inviter_name: string;
        description: string;
        role_label: string;
        expires_on: string;
    } | null;
};

export default function Invite({ state, message, viewer, token, invite }: Props) {
    return (
        <>
            <Head title="Invitation" />
            <div className="space-y-6 text-center">
                {invite && (
                    <p className="text-sm">
                        <span className="font-medium">
                            {invite.inviter_name}
                        </span>{' '}
                        invited you to {invite.description}.
                    </p>
                )}

                {state !== 'open' ? (
                    <div className="space-y-4">
                        {message && (
                            <p className="text-sm text-muted-foreground">
                                {message}
                            </p>
                        )}
                        <Button asChild className="w-full">
                            <Link
                                href={state === 'accepted' ? dashboard() : home()}
                            >
                                {state === 'accepted'
                                    ? 'Go to dashboard'
                                    : 'Go to Ibudo'}
                            </Link>
                        </Button>
                    </div>
                ) : (
                    <div className="space-y-4">
                        {invite && (
                            <p className="text-xs text-muted-foreground">
                                Role: {invite.role_label} · Expires{' '}
                                {invite.expires_on}
                            </p>
                        )}

                        {viewer === 'guest_new' && (
                            <>
                                <Button asChild className="w-full">
                                    <Link href={register(token)}>
                                        Create your account
                                    </Link>
                                </Button>
                                <p className="text-sm text-muted-foreground">
                                    Already have an account?{' '}
                                    <TextLink href={login()}>Log in</TextLink>
                                </p>
                            </>
                        )}

                        {viewer === 'guest_existing' && (
                            <Button asChild className="w-full">
                                <Link href={login()}>Log in to accept</Link>
                            </Button>
                        )}

                        {viewer === 'unverified' && (
                            <Button asChild className="w-full">
                                <Link href={notice()}>
                                    Verify your phone number
                                </Link>
                            </Button>
                        )}

                        {viewer === 'mismatch' && (
                            <>
                                <p className="text-sm text-muted-foreground">
                                    This invite was sent to a different phone
                                    number. Log out and sign in with the number
                                    that received the SMS.
                                </p>
                                <TextLink href={logout()} method="post">
                                    Log out
                                </TextLink>
                            </>
                        )}

                        {viewer === 'ready' && (
                            <Form {...accept.form(token)}>
                                {({ processing, errors }) => (
                                    <div className="space-y-2">
                                        <Button
                                            type="submit"
                                            className="w-full"
                                            disabled={processing}
                                            data-test="accept-invite"
                                        >
                                            {processing && <Spinner />}
                                            Accept invite
                                        </Button>
                                        <InputError message={errors.invite} />
                                    </div>
                                )}
                            </Form>
                        )}
                    </div>
                )}
            </div>
        </>
    );
}

Invite.layout = {
    title: 'You have been invited',
    description: 'Accept to get access on Ibudo',
};
```

`resources/js/pages/auth/invite-register.tsx`:

```tsx
import { Form, Head } from '@inertiajs/react';
import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { store } from '@/routes/invites/register';

type Props = {
    token: string;
    maskedPhone: string;
    description: string;
    passwordRules: string;
};

export default function InviteRegister({
    token,
    maskedPhone,
    description,
    passwordRules,
}: Props) {
    return (
        <>
            <Head title="Create your account" />
            <Form
                {...store.form(token)}
                resetOnSuccess={['password', 'password_confirmation']}
                disableWhileProcessing
                className="flex flex-col gap-6"
            >
                {({ processing, errors }) => (
                    <div className="grid gap-6">
                        <p className="text-center text-sm text-muted-foreground">
                            You were invited to {description}. Your account
                            uses the phone number {maskedPhone}; we will text
                            you a code to confirm it.
                        </p>

                        <div className="grid gap-2">
                            <Label htmlFor="name">Name</Label>
                            <Input
                                id="name"
                                name="name"
                                required
                                autoFocus
                                autoComplete="name"
                                placeholder="Full name"
                            />
                            <InputError message={errors.name} />
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="email">
                                Email address (optional)
                            </Label>
                            <Input
                                id="email"
                                name="email"
                                type="email"
                                autoComplete="email"
                                placeholder="email@example.com"
                            />
                            <InputError message={errors.email} />
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="password">Password</Label>
                            <PasswordInput
                                id="password"
                                name="password"
                                required
                                autoComplete="new-password"
                                placeholder="Password"
                                passwordrules={passwordRules}
                            />
                            <InputError message={errors.password} />
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="password_confirmation">
                                Confirm password
                            </Label>
                            <PasswordInput
                                id="password_confirmation"
                                name="password_confirmation"
                                required
                                autoComplete="new-password"
                                placeholder="Confirm password"
                                passwordrules={passwordRules}
                            />
                            <InputError
                                message={errors.password_confirmation}
                            />
                        </div>

                        <Button
                            type="submit"
                            className="w-full"
                            data-test="invite-register-button"
                        >
                            {processing && <Spinner />}
                            Create account
                        </Button>
                    </div>
                )}
            </Form>
        </>
    );
}

InviteRegister.layout = {
    title: 'Create your account',
    description: 'Set a password to accept your invite',
};
```

- [ ] **Step 5: Run tests to verify they pass**

Run: `php artisan test tests/Feature/Identity && php artisan test`
Expected: PASS.

- [ ] **Step 6: Commit**

```bash
composer lint && composer test
npm run check:fix && npm run build && npm run types:check
git add -A
git commit -m "feat(identity): invite acceptance with verified phone match and invite-only registration"
```

---

### Task 8 (8a): Manager management backend (handler, policy, requests, controllers)

**Files:**
- Create: `app/Modules/Portfolio/Invites/ManagerInviteHandler.php`, `app/Modules/Portfolio/Policies/ManagerAssignmentPolicy.php`, `app/Modules/Portfolio/Http/Requests/ManagerAccessRequest.php`, `app/Modules/Portfolio/Http/Requests/ManagerInviteRequest.php`, `app/Modules/Portfolio/Http/Requests/ManagerAssignmentRequest.php`, `app/Modules/Portfolio/Http/Controllers/ManagerController.php`, `app/Modules/Portfolio/Http/Controllers/ManagerInviteController.php`
- Modify: `app/Modules/Portfolio/routes.php`, `app/Modules/Portfolio/PortfolioServiceProvider.php`
- Test: `tests/Feature/Portfolio/ManagerManagementTest.php`

**Interfaces:**
- Consumes: `InviteService::create()/resend()/revoke()`, `InviteHandlers::register()`, `InviteHandler`, `InviteUnavailableException`, `Invite`, `InviteStatus`, `AuditLogger::record()`, `CurrentLandlord`, `LandlordAccess::isOwner()`, `LandlordContext::SESSION_KEY`, `ManagerAssignment`, `ManagerScope`, `LandlordPermission::assignable()/options()/label()`, `PhoneNumber::normalize()`.
- Produces:
  - `ManagerInviteHandler` (registered for `Role::Manager`): `describe()` = `help manage {display_name}'s properties`; `accept()` refuses the landlord's owner, creates or updates the active assignment from the invite payload (`scope`, `property_ids` filtered to the landlord's properties, `permissions` filtered to valid values), turns a concurrent duplicate insert (`UniqueConstraintViolationException`) into `InviteUnavailableException('You already manage this landlord.')`, sets session `LandlordContext::SESSION_KEY`, audits `manager.assigned`
  - `ManagerAssignmentPolicy`: `viewAny`, `create` = owner of current landlord; `update`, `delete` = owner of the assignment's landlord and assignment active
  - `ManagerAccessRequest::access(): array{scope: string, property_ids: list<int>, permissions: list<string>}`; validation: `scope` enum, `property_ids` required (min 1, own properties) when `scope=selected`, `permissions.*` in `LandlordPermission::assignable()`; any of `tenants.create`, `tenants.edit`, `leases.manage` requires `tenants.view` (message `Tenant and lease actions need "View tenants".`)
  - Routes (landlord middleware): `managers.index` GET `/managers`, `managers.create` GET `/managers/create`, `managers.store` POST `/managers` (`throttle:10,1`), `managers.edit` GET `/managers/{assignment}/edit`, `managers.update` PUT `/managers/{assignment}`, `managers.destroy` DELETE `/managers/{assignment}`, `manager-invites.resend` POST `/manager-invites/{invite}/resend` (`throttle:10,1`), `manager-invites.destroy` DELETE `/manager-invites/{invite}`
  - Store refuses the owner's own phone (`You cannot invite yourself.`) and a phone that already manages this landlord (`This person already manages your properties.`)
  - Audit actions `manager.invited`, `manager.invite_resent`, `manager.invite_revoked`, `manager.updated`, `manager.revoked`, `manager.assigned`
  - Inertia responses (pages built in Task 9): `managers/index` `managers: list<{id, name, phone, scope_label, property_names, permission_labels}>`, `invites: list<{id, phone, scope_label, sent_on, expires_on, expired}>`; `managers/create` `properties`, `permissions`, `scopes`; `managers/edit` `manager: {id, name, phone, scope, property_ids, permissions}` plus the same options

- [ ] **Step 1: Write failing tests**

`tests/Feature/Portfolio/ManagerManagementTest.php`:

```php
<?php

namespace Tests\Feature\Portfolio;

use App\Models\User;
use App\Modules\Admin\Models\AuditLog;
use App\Modules\Identity\Enums\Role;
use App\Modules\Identity\Invites\AcceptInvite;
use App\Modules\Identity\Invites\InviteUnavailableException;
use App\Modules\Identity\Models\Invite;
use App\Modules\Portfolio\Access\LandlordContext;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\ManagerScope;
use App\Modules\Portfolio\Models\ManagerAssignment;
use App\Modules\Portfolio\Models\Property;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\CreatesLandlords;
use Tests\Concerns\CreatesManagers;
use Tests\TestCase;

class ManagerManagementTest extends TestCase
{
    use CreatesLandlords, CreatesManagers, RefreshDatabase;

    private const PHONE = '+2348061234567';

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function invitePayload(array $overrides = []): array
    {
        return array_merge(['phone' => '0806 123 4567', 'scope' => 'all', 'permissions' => ['tenants.view']], $overrides);
    }

    public function test_owner_invites_a_manager_by_sms_and_the_invite_is_audited(): void
    {
        $landlord = $this->createLandlord();
        $property = Property::factory()->for($landlord)->create();

        $this->actingAs($landlord->owner)->post(route('managers.store'), $this->invitePayload([
            'scope' => 'selected',
            'property_ids' => [$property->id],
            'permissions' => ['tenants.view', 'leases.manage'],
        ]))->assertRedirect(route('managers.index'));

        $invite = Invite::query()->firstOrFail();
        $this->assertSame(Role::Manager, $invite->role);
        $this->assertSame(self::PHONE, $invite->phone);
        $this->assertSame($landlord->id, $invite->landlord_id);
        // jsonb does not keep key order, so compare with assertEquals.
        $this->assertEquals(
            ['scope' => 'selected', 'property_ids' => [$property->id], 'permissions' => ['tenants.view', 'leases.manage']],
            $invite->payload,
        );
        $this->assertNotNull($this->sms->lastInviteTokenFor(self::PHONE));
        $this->assertStringContainsString("help manage {$landlord->display_name}'s properties", $this->sms->sent[0]['message']);

        $log = AuditLog::query()->where('action', 'manager.invited')->firstOrFail();
        $this->assertSame($landlord->owner_user_id, $log->actor_user_id);
        $this->assertSame($landlord->id, $log->landlord_id);

        $this->actingAs($landlord->owner)->get(route('managers.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('managers', 0)
                ->has('invites', 1)
                ->where('invites.0.phone', self::PHONE)
                ->where('invites.0.scope_label', 'Selected properties')
                ->where('invites.0.expired', false));
    }

    public function test_invite_validation(): void
    {
        $landlord = $this->createLandlord();
        $foreign = Property::factory()->create();
        $owner = $landlord->owner;
        $existing = $this->createManager($landlord)->manager;

        $this->actingAs($owner)->post(route('managers.store'), $this->invitePayload(['scope' => 'selected']))
            ->assertSessionHasErrors(['property_ids' => 'Choose at least one property.']);
        $this->actingAs($owner)->post(route('managers.store'), $this->invitePayload(['scope' => 'selected', 'property_ids' => [$foreign->id]]))
            ->assertSessionHasErrors('property_ids.0');
        $this->actingAs($owner)->post(route('managers.store'), $this->invitePayload(['permissions' => ['payments.view']]))
            ->assertSessionHasErrors('permissions.0');
        $this->actingAs($owner)->post(route('managers.store'), $this->invitePayload(['permissions' => ['leases.manage']]))
            ->assertSessionHasErrors(['permissions' => 'Tenant and lease actions need "View tenants".']);
        $this->actingAs($owner)->post(route('managers.store'), $this->invitePayload(['phone' => '12345']))
            ->assertSessionHasErrors('phone');
        $this->actingAs($owner)->post(route('managers.store'), $this->invitePayload(['phone' => $owner->phone]))
            ->assertSessionHasErrors(['phone' => 'You cannot invite yourself.']);
        $this->actingAs($owner)->post(route('managers.store'), $this->invitePayload(['phone' => $existing->phone]))
            ->assertSessionHasErrors(['phone' => 'This person already manages your properties.']);

        $this->assertDatabaseCount('invites', 0);
    }

    public function test_managers_cannot_manage_managers(): void
    {
        $landlord = $this->createLandlord();
        $manager = $this->createManager($landlord, ManagerScope::All, LandlordPermission::assignable())->manager;
        $other = $this->createManager($landlord);
        $invite = Invite::factory()->create(['landlord_id' => $landlord->id]);

        $this->actingAs($manager)->get(route('managers.index'))->assertForbidden();
        $this->actingAs($manager)->get(route('managers.create'))->assertForbidden();
        $this->actingAs($manager)->post(route('managers.store'), ['phone' => 'bad', 'scope' => 'bogus'])->assertForbidden();
        $this->actingAs($manager)->get(route('managers.edit', $other))->assertForbidden();
        $this->actingAs($manager)->put(route('managers.update', $other), ['scope' => 'bogus'])->assertForbidden();
        $this->actingAs($manager)->delete(route('managers.destroy', $other))->assertForbidden();
        $this->actingAs($manager)->post(route('manager-invites.resend', $invite))->assertForbidden();
        $this->actingAs($manager)->delete(route('manager-invites.destroy', $invite))->assertForbidden();

        $this->assertNull($other->fresh()?->revoked_at);
    }

    public function test_invited_user_accepts_gets_scoped_access_and_revocation_is_immediate(): void
    {
        $landlord = $this->createLandlord();
        $a = Property::factory()->for($landlord)->create();
        Property::factory()->for($landlord)->create();
        $user = User::factory()->create(['phone' => self::PHONE]);

        $this->actingAs($landlord->owner)->post(route('managers.store'), $this->invitePayload([
            'scope' => 'selected', 'property_ids' => [$a->id], 'permissions' => ['tenants.view'],
        ]));
        $token = (string) $this->sms->lastInviteTokenFor(self::PHONE);

        $this->actingAs($user)->post(route('invites.accept', $token))->assertRedirect(route('dashboard'));

        $assignment = ManagerAssignment::query()->active()->where('manager_user_id', $user->id)->firstOrFail();
        $this->assertSame($landlord->id, $assignment->landlord_id);
        $this->assertSame(ManagerScope::Selected, $assignment->scope);
        $this->assertSame(['tenants.view'], $assignment->permissions);
        $this->assertSame([$a->id], $assignment->properties()->pluck('properties.id')->all());
        $this->assertSame(Role::Manager, User::query()->findOrFail($user->id)->activeRole());
        $this->assertSame($landlord->id, session(LandlordContext::SESSION_KEY));
        $this->assertSame(1, AuditLog::query()->where('action', 'manager.assigned')->where('actor_user_id', $user->id)->count());

        $this->actingAs($user)->get(route('properties.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('properties', 1)->where('properties.0.id', $a->id));
        $this->actingAs($user)->get(route('tenants.index'))->assertOk();

        $this->actingAs($landlord->owner)->delete(route('managers.destroy', $assignment))
            ->assertRedirect(route('managers.index'));
        $this->assertNotNull($assignment->fresh()?->revoked_at);
        $this->assertSame(1, AuditLog::query()->where('action', 'manager.revoked')->where('landlord_id', $landlord->id)->count());

        $this->actingAs($user)->get(route('properties.index'))->assertRedirect(route('landlord-context.edit'));
    }

    public function test_owner_edits_scope_and_permissions_with_audit(): void
    {
        $landlord = $this->createLandlord();
        $a = Property::factory()->for($landlord)->create();
        Property::factory()->for($landlord)->create();
        $assignment = $this->createManager($landlord, ManagerScope::Selected, [LandlordPermission::TenantsView], [$a]);

        $this->actingAs($landlord->owner)->get(route('managers.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('managers', 1)
                ->where('managers.0.name', $assignment->manager->name)
                ->where('managers.0.permission_labels', ['View tenants'])
                ->where('managers.0.property_names', [$a->name]));
        $this->actingAs($landlord->owner)->get(route('managers.edit', $assignment))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('manager.scope', 'selected')
                ->where('manager.property_ids', [$a->id])
                ->where('manager.permissions', ['tenants.view'])
                ->has('properties', 2)
                ->has('permissions', count(LandlordPermission::assignable())));

        $this->actingAs($assignment->manager)->get(route('leases.create'))->assertForbidden();

        $this->actingAs($landlord->owner)->put(route('managers.update', $assignment), [
            'scope' => 'all', 'permissions' => ['tenants.view', 'leases.manage'],
        ])->assertRedirect(route('managers.index'));

        $fresh = $assignment->fresh();
        $this->assertSame(ManagerScope::All, $fresh?->scope);
        $this->assertSame(['tenants.view', 'leases.manage'], $fresh?->permissions);
        $this->assertSame(0, $fresh?->properties()->count());
        $log = AuditLog::query()->where('action', 'manager.updated')->firstOrFail();
        $this->assertEquals(['scope' => 'selected', 'property_ids' => [$a->id], 'permissions' => ['tenants.view']], $log->before);
        $this->assertEquals(['scope' => 'all', 'property_ids' => [], 'permissions' => ['tenants.view', 'leases.manage']], $log->after);

        $this->actingAs($assignment->manager)->get(route('leases.create'))->assertOk();
    }

    public function test_revoked_assignment_cannot_be_edited(): void
    {
        $landlord = $this->createLandlord();
        $assignment = $this->createManager($landlord);
        $assignment->forceFill(['revoked_at' => now()])->save();

        $this->actingAs($landlord->owner)->get(route('managers.edit', $assignment))->assertForbidden();
        $this->actingAs($landlord->owner)->delete(route('managers.destroy', $assignment))->assertForbidden();
    }

    public function test_resend_rotates_the_link_and_revoke_cancels_it(): void
    {
        $landlord = $this->createLandlord();
        $owner = $landlord->owner;
        $this->actingAs($owner)->post(route('managers.store'), $this->invitePayload());
        $old = (string) $this->sms->lastInviteTokenFor(self::PHONE);
        $invite = Invite::query()->firstOrFail();

        $this->actingAs($owner)->post(route('manager-invites.resend', $invite))->assertRedirect(route('managers.index'));
        $new = (string) $this->sms->lastInviteTokenFor(self::PHONE);
        $this->assertNotSame($old, $new);
        $this->get(route('invites.show', $old))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('state', 'invalid'));

        $this->actingAs($owner)->delete(route('manager-invites.destroy', $invite))->assertRedirect(route('managers.index'));
        $this->get(route('invites.show', $new))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('message', 'This invite was cancelled.'));

        $this->assertSame(1, AuditLog::query()->where('action', 'manager.invite_resent')->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'manager.invite_revoked')->count());
        $this->actingAs($owner)->post(route('manager-invites.resend', $invite))->assertNotFound();
        $this->actingAs($owner)->post(route('manager-invites.resend', Invite::factory()->create()))->assertNotFound();
    }

    public function test_one_manager_login_serves_several_landlords(): void
    {
        $first = $this->createLandlord();
        $second = $this->createLandlord();
        $user = User::factory()->create(['phone' => self::PHONE]);

        foreach ([$first, $second] as $landlord) {
            $this->actingAs($landlord->owner)->post(route('managers.store'), $this->invitePayload())
                ->assertRedirect(route('managers.index'));
            $token = (string) $this->sms->lastInviteTokenFor(self::PHONE);
            $this->actingAs($user)->post(route('invites.accept', $token))->assertRedirect(route('dashboard'));
        }

        $this->assertSame(2, ManagerAssignment::query()->active()->where('manager_user_id', $user->id)->count());
        $this->actingAs($user)->withSession([LandlordContext::SESSION_KEY => null])
            ->get(route('dashboard'))->assertRedirect(route('landlord-context.edit'));
        $this->actingAs($user)->get(route('landlord-context.edit'))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('landlords', 2));
    }

    public function test_owner_cannot_accept_a_manager_invite_for_their_own_landlord(): void
    {
        $landlord = $this->createLandlord();
        $invite = Invite::factory()->create([
            'landlord_id' => $landlord->id,
            'inviter_user_id' => $landlord->owner_user_id,
            'phone' => $landlord->owner->phone,
            'token_hash' => Invite::hashToken('owner-self-invite-token'),
            'payload' => ['scope' => 'all', 'property_ids' => [], 'permissions' => []],
        ]);

        $this->expectException(InviteUnavailableException::class);
        $this->expectExceptionMessage('You cannot be a manager of your own account.');

        app(AcceptInvite::class)->handle($invite, 'owner-self-invite-token', $landlord->owner);
    }
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test tests/Feature/Portfolio/ManagerManagementTest.php`
Expected: FAIL with `Route [managers.store] not defined.` and `No invite handler is registered for role [manager].`

- [ ] **Step 3: Handler, policy, provider wiring, routes**

`app/Modules/Portfolio/Invites/ManagerInviteHandler.php`:

```php
<?php

namespace App\Modules\Portfolio\Invites;

use App\Models\User;
use App\Modules\Admin\Audit\AuditLogger;
use App\Modules\Identity\Contracts\InviteHandler;
use App\Modules\Identity\Invites\InviteUnavailableException;
use App\Modules\Identity\Models\Invite;
use App\Modules\Portfolio\Access\LandlordContext;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\ManagerScope;
use App\Modules\Portfolio\Models\Landlord;
use App\Modules\Portfolio\Models\ManagerAssignment;
use App\Modules\Portfolio\Models\Property;
use Illuminate\Database\UniqueConstraintViolationException;

final class ManagerInviteHandler implements InviteHandler
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function describe(Invite $invite): string
    {
        $name = Landlord::query()->whereKey($invite->landlord_id)->value('display_name');

        return 'help manage '.(is_string($name) ? $name : 'a landlord')."'s properties";
    }

    public function accept(Invite $invite, User $user): void
    {
        $landlord = Landlord::query()->findOrFail($invite->landlord_id);

        if ($landlord->owner_user_id === $user->id) {
            throw new InviteUnavailableException('You cannot be a manager of your own account.');
        }

        $scope = ManagerScope::tryFrom((string) ($invite->payload['scope'] ?? '')) ?? ManagerScope::Selected;
        $requestedProperties = $invite->payload['property_ids'] ?? [];
        $propertyIds = $scope === ManagerScope::Selected && is_array($requestedProperties)
            ? Property::query()
                ->where('landlord_id', $landlord->id)
                ->whereIn('id', array_map('intval', $requestedProperties))
                ->orderBy('id')
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all()
            : [];
        $requestedPermissions = $invite->payload['permissions'] ?? [];
        $permissions = is_array($requestedPermissions)
            ? array_values(array_filter(array_map(
                fn ($value) => LandlordPermission::tryFrom((string) $value)?->value,
                $requestedPermissions,
            )))
            : [];

        $assignment = ManagerAssignment::query()
            ->active()
            ->where('manager_user_id', $user->id)
            ->where('landlord_id', $landlord->id)
            ->lockForUpdate()
            ->first() ?? new ManagerAssignment;

        try {
            $assignment->forceFill([
                'manager_user_id' => $user->id,
                'landlord_id' => $landlord->id,
                'scope' => $scope,
                'permissions' => $permissions,
            ])->save();
        } catch (UniqueConstraintViolationException) {
            // A concurrent acceptance created the active assignment first (manager_assignments_one_active).
            throw new InviteUnavailableException('You already manage this landlord.');
        }
        $assignment->properties()->sync($propertyIds);

        session()->put(LandlordContext::SESSION_KEY, $landlord->id);

        $this->audit->record('manager.assigned', $assignment, after: [
            'scope' => $scope->value,
            'property_ids' => $propertyIds,
            'permissions' => $permissions,
            'invite_id' => $invite->id,
        ], landlordId: $landlord->id);
    }
}
```

`app/Modules/Portfolio/Policies/ManagerAssignmentPolicy.php`:

```php
<?php

namespace App\Modules\Portfolio\Policies;

use App\Models\User;
use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Models\ManagerAssignment;

/**
 * Managing managers is owner-only, always.
 */
class ManagerAssignmentPolicy
{
    public function __construct(
        private readonly LandlordAccess $access,
        private readonly CurrentLandlord $current,
    ) {}

    public function viewAny(User $user): bool
    {
        $landlordId = $this->current->id();

        return $landlordId !== null && $this->access->isOwner($user, $landlordId);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, ManagerAssignment $assignment): bool
    {
        return $assignment->revoked_at === null && $this->access->isOwner($user, $assignment->landlord_id);
    }

    public function delete(User $user, ManagerAssignment $assignment): bool
    {
        return $this->update($user, $assignment);
    }
}
```

In `app/Modules/Portfolio/PortfolioServiceProvider.php` add the imports:

```php
use App\Modules\Identity\Enums\Role;
use App\Modules\Identity\Invites\InviteHandlers;
use App\Modules\Portfolio\Invites\ManagerInviteHandler;
use App\Modules\Portfolio\Models\ManagerAssignment;
use App\Modules\Portfolio\Policies\ManagerAssignmentPolicy;
```

and in `boot()` replace:

```php
        Gate::policy(Unit::class, UnitPolicy::class);
```

with:

```php
        Gate::policy(Unit::class, UnitPolicy::class);
        Gate::policy(ManagerAssignment::class, ManagerAssignmentPolicy::class);

        $this->app->make(InviteHandlers::class)->register(Role::Manager, ManagerInviteHandler::class);
```

Replace `app/Modules/Portfolio/routes.php` with:

```php
<?php

use App\Modules\Portfolio\Http\Controllers\ManagerController;
use App\Modules\Portfolio\Http\Controllers\ManagerInviteController;
use App\Modules\Portfolio\Http\Controllers\PropertyController;
use App\Modules\Portfolio\Http\Controllers\UnitController;
use Illuminate\Support\Facades\Route;

// Landlord-context routes. The provider wraps this file in the landlord middleware stack.
Route::resource('properties', PropertyController::class);
Route::resource('properties.units', UnitController::class)
    ->shallow()
    ->only(['store', 'edit', 'update', 'destroy']);

// Owner-only (ManagerAssignmentPolicy).
Route::get('managers', [ManagerController::class, 'index'])->name('managers.index');
Route::get('managers/create', [ManagerController::class, 'create'])->name('managers.create');
Route::post('managers', [ManagerController::class, 'store'])->middleware('throttle:10,1')->name('managers.store');
Route::get('managers/{assignment}/edit', [ManagerController::class, 'edit'])->name('managers.edit');
Route::put('managers/{assignment}', [ManagerController::class, 'update'])->name('managers.update');
Route::delete('managers/{assignment}', [ManagerController::class, 'destroy'])->name('managers.destroy');
Route::post('manager-invites/{invite}/resend', [ManagerInviteController::class, 'resend'])
    ->middleware('throttle:10,1')
    ->name('manager-invites.resend');
Route::delete('manager-invites/{invite}', [ManagerInviteController::class, 'destroy'])->name('manager-invites.destroy');
```

- [ ] **Step 4: Form requests**

`app/Modules/Portfolio/Http/Requests/ManagerAccessRequest.php`:

```php
<?php

namespace App\Modules\Portfolio\Http\Requests;

use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\ManagerScope;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Shared scope/property/permission rules for inviting and editing managers.
 */
abstract class ManagerAccessRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    protected function accessRules(): array
    {
        $landlordId = app(CurrentLandlord::class)->get()->id;

        return [
            'scope' => ['required', Rule::enum(ManagerScope::class)],
            'property_ids' => ['exclude_unless:scope,selected', 'required', 'array', 'min:1'],
            'property_ids.*' => [
                'exclude_unless:scope,selected', 'integer', 'distinct',
                Rule::exists('properties', 'id')->where('landlord_id', $landlordId),
            ],
            'permissions' => [
                'nullable', 'array',
                function (string $attribute, mixed $value, Closure $fail): void {
                    $values = is_array($value) ? $value : [];
                    $needsView = array_intersect($values, [
                        LandlordPermission::TenantsCreate->value,
                        LandlordPermission::TenantsEdit->value,
                        LandlordPermission::LeasesManage->value,
                    ]) !== [];

                    if ($needsView && ! in_array(LandlordPermission::TenantsView->value, $values, true)) {
                        $fail('Tenant and lease actions need "View tenants".');
                    }
                },
            ],
            'permissions.*' => [
                'string', 'distinct',
                Rule::in(array_map(fn (LandlordPermission $permission) => $permission->value, LandlordPermission::assignable())),
            ],
        ];
    }

    /**
     * @return array{scope: string, property_ids: list<int>, permissions: list<string>}
     */
    public function access(): array
    {
        $scope = ManagerScope::from((string) $this->validated('scope'));
        $propertyIds = $scope === ManagerScope::Selected ? $this->validated('property_ids') : [];
        $permissions = $this->validated('permissions');

        $propertyIds = is_array($propertyIds) ? array_map('intval', $propertyIds) : [];
        sort($propertyIds);

        return [
            'scope' => $scope->value,
            'property_ids' => array_values($propertyIds),
            'permissions' => is_array($permissions) ? array_values(array_map('strval', $permissions)) : [],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'phone.phone' => 'Enter a valid Nigerian phone number.',
            'property_ids.required' => 'Choose at least one property.',
            'property_ids.min' => 'Choose at least one property.',
            'property_ids.*.exists' => 'Choose properties from your own portfolio.',
        ];
    }
}
```

`app/Modules/Portfolio/Http/Requests/ManagerInviteRequest.php`:

```php
<?php

namespace App\Modules\Portfolio\Http\Requests;

use App\Modules\Identity\Support\PhoneNumber;
use App\Modules\Portfolio\Models\ManagerAssignment;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class ManagerInviteRequest extends ManagerAccessRequest
{
    /**
     * Authorize before validation so non-owners never reach the validator.
     */
    public function authorize(): bool
    {
        return Gate::allows('create', ManagerAssignment::class);
    }

    protected function prepareForValidation(): void
    {
        $phone = $this->input('phone');
        $email = $this->input('email');

        $this->merge([
            'phone' => is_string($phone) ? (PhoneNumber::normalize($phone) ?? $phone) : $phone,
            'email' => is_string($email) && trim($email) !== '' ? Str::lower(trim($email)) : null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'phone' => ['required', 'string', 'phone:NG'],
            'email' => ['nullable', 'string', 'email', 'max:255'],
            ...$this->accessRules(),
        ];
    }
}
```

`app/Modules/Portfolio/Http/Requests/ManagerAssignmentRequest.php`:

```php
<?php

namespace App\Modules\Portfolio\Http\Requests;

use App\Modules\Portfolio\Models\ManagerAssignment;
use Illuminate\Support\Facades\Gate;

class ManagerAssignmentRequest extends ManagerAccessRequest
{
    public function authorize(): bool
    {
        $assignment = $this->route('assignment');

        return $assignment instanceof ManagerAssignment && Gate::allows('update', $assignment);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->accessRules();
    }
}
```

- [ ] **Step 5: Controllers**

`app/Modules/Portfolio/Http/Controllers/ManagerController.php`:

```php
<?php

namespace App\Modules\Portfolio\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Admin\Audit\AuditLogger;
use App\Modules\Identity\Enums\InviteStatus;
use App\Modules\Identity\Enums\Role;
use App\Modules\Identity\Invites\InviteService;
use App\Modules\Identity\Models\Invite;
use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\ManagerScope;
use App\Modules\Portfolio\Http\Requests\ManagerAssignmentRequest;
use App\Modules\Portfolio\Http\Requests\ManagerInviteRequest;
use App\Modules\Portfolio\Models\ManagerAssignment;
use App\Modules\Portfolio\Models\Property;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ManagerController extends Controller
{
    public function __construct(
        private readonly CurrentLandlord $current,
        private readonly InviteService $invites,
        private readonly AuditLogger $audit,
    ) {}

    public function index(): Response
    {
        Gate::authorize('viewAny', ManagerAssignment::class);

        $landlordId = $this->current->get()->id;

        $managers = ManagerAssignment::query()
            ->active()
            ->where('landlord_id', $landlordId)
            ->with(['manager', 'properties'])
            ->orderBy('id')
            ->get()
            ->map(fn (ManagerAssignment $assignment) => [
                'id' => $assignment->id,
                'name' => $assignment->manager->name,
                'phone' => $assignment->manager->phone,
                'scope_label' => $assignment->scope->label(),
                'property_names' => $assignment->scope === ManagerScope::Selected
                    ? $assignment->properties->sortBy('name')->pluck('name')->values()->all()
                    : [],
                'permission_labels' => array_map(fn (LandlordPermission $permission) => $permission->label(), $assignment->permissionList()),
            ]);

        $invites = Invite::query()
            ->where('landlord_id', $landlordId)
            ->where('role', Role::Manager->value)
            ->whereNull('accepted_at')
            ->whereNull('revoked_at')
            ->orderByDesc('updated_at')
            ->get()
            ->map(fn (Invite $invite) => [
                'id' => $invite->id,
                'phone' => $invite->phone,
                'scope_label' => ManagerScope::tryFrom((string) ($invite->payload['scope'] ?? ''))?->label() ?? '',
                'sent_on' => $invite->updated_at?->toDateString(),
                'expires_on' => $invite->expires_at->toDateString(),
                'expired' => $invite->status() === InviteStatus::Expired,
            ]);

        return Inertia::render('managers/index', ['managers' => $managers, 'invites' => $invites]);
    }

    public function create(): Response
    {
        Gate::authorize('create', ManagerAssignment::class);

        return Inertia::render('managers/create', $this->formOptions());
    }

    public function store(ManagerInviteRequest $request): RedirectResponse
    {
        Gate::authorize('create', ManagerAssignment::class);

        /** @var User $owner */
        $owner = $request->user();
        $landlord = $this->current->get();
        $phone = (string) $request->validated('phone');
        $email = $request->validated('email');

        if ($phone === $owner->phone) {
            return back()->withErrors(['phone' => 'You cannot invite yourself.'])->withInput();
        }

        $alreadyManager = ManagerAssignment::query()
            ->active()
            ->where('landlord_id', $landlord->id)
            ->whereHas('manager', fn ($query) => $query->where('phone', $phone))
            ->exists();

        if ($alreadyManager) {
            return back()->withErrors(['phone' => 'This person already manages your properties.'])->withInput();
        }

        $access = $request->access();
        $invite = $this->invites->create(
            $owner,
            $landlord->id,
            Role::Manager,
            $phone,
            is_string($email) ? $email : null,
            payload: $access,
        );

        $this->audit->record('manager.invited', $invite, after: ['phone' => $phone, ...$access], landlordId: $landlord->id);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Invite sent by SMS.']);

        return to_route('managers.index');
    }

    public function edit(ManagerAssignment $assignment): Response
    {
        Gate::authorize('update', $assignment);

        return Inertia::render('managers/edit', [
            'manager' => [
                'id' => $assignment->id,
                'name' => $assignment->manager->name,
                'phone' => $assignment->manager->phone,
                ...$this->snapshot($assignment),
            ],
            ...$this->formOptions(),
        ]);
    }

    public function update(ManagerAssignmentRequest $request, ManagerAssignment $assignment): RedirectResponse
    {
        Gate::authorize('update', $assignment);

        $before = $this->snapshot($assignment);
        $access = $request->access();

        DB::transaction(function () use ($assignment, $access): void {
            $assignment->fill(['scope' => $access['scope'], 'permissions' => $access['permissions']])->save();
            $assignment->properties()->sync($access['property_ids']);
        });

        $this->audit->record('manager.updated', $assignment, $before, $this->snapshot($assignment->refresh()), $assignment->landlord_id);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Manager access updated.']);

        return to_route('managers.index');
    }

    public function destroy(ManagerAssignment $assignment): RedirectResponse
    {
        Gate::authorize('delete', $assignment);

        $before = $this->snapshot($assignment);
        $assignment->forceFill(['revoked_at' => now()])->save();

        $this->audit->record('manager.revoked', $assignment, $before, ['revoked_at' => $assignment->revoked_at?->toIso8601String()], $assignment->landlord_id);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Manager access removed.']);

        return to_route('managers.index');
    }

    /**
     * @return array{scope: string, property_ids: list<int>, permissions: list<string>}
     */
    private function snapshot(ManagerAssignment $assignment): array
    {
        return [
            'scope' => $assignment->scope->value,
            'property_ids' => $assignment->properties()
                ->orderBy('properties.id')
                ->pluck('properties.id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all(),
            'permissions' => array_values($assignment->permissions),
        ];
    }

    /**
     * @return array{properties: list<array{id: int, name: string}>, permissions: list<array{value: string, label: string}>, scopes: list<array{value: string, label: string}>}
     */
    private function formOptions(): array
    {
        return [
            'properties' => Property::query()
                ->where('landlord_id', $this->current->get()->id)
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (Property $property) => ['id' => $property->id, 'name' => $property->name])
                ->values()
                ->all(),
            'permissions' => LandlordPermission::options(),
            'scopes' => ManagerScope::options(),
        ];
    }
}
```

`app/Modules/Portfolio/Http/Controllers/ManagerInviteController.php`:

```php
<?php

namespace App\Modules\Portfolio\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Admin\Audit\AuditLogger;
use App\Modules\Identity\Enums\Role;
use App\Modules\Identity\Invites\InviteService;
use App\Modules\Identity\Models\Invite;
use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Models\ManagerAssignment;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

class ManagerInviteController extends Controller
{
    public function __construct(
        private readonly CurrentLandlord $current,
        private readonly InviteService $invites,
        private readonly AuditLogger $audit,
    ) {}

    public function resend(Invite $invite): RedirectResponse
    {
        Gate::authorize('create', ManagerAssignment::class);
        $this->ensureOpenManagerInvite($invite);

        $this->invites->resend($invite);
        $this->audit->record('manager.invite_resent', $invite, landlordId: $invite->landlord_id);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Invite sent again.']);

        return to_route('managers.index');
    }

    public function destroy(Invite $invite): RedirectResponse
    {
        Gate::authorize('create', ManagerAssignment::class);
        $this->ensureOpenManagerInvite($invite);

        $this->invites->revoke($invite);
        $this->audit->record('manager.invite_revoked', $invite, landlordId: $invite->landlord_id);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Invite cancelled.']);

        return to_route('managers.index');
    }

    private function ensureOpenManagerInvite(Invite $invite): void
    {
        abort_unless(
            $invite->landlord_id === $this->current->get()->id
                && $invite->role === Role::Manager
                && $invite->accepted_at === null
                && $invite->revoked_at === null,
            404,
        );
    }
}
```

- [ ] **Step 6: Run tests to verify they pass**

Run: `php artisan test tests/Feature/Portfolio/ManagerManagementTest.php && php artisan test`
Expected: PASS (`InviteServiceTest` and `InviteAcceptanceTest` re-register the fake handler for `Role::Manager` in `setUp()`, overriding the real one). The tests do not call `component()` because `inertia.testing.ensure_pages_exist` is on and the pages arrive in Task 9.

- [ ] **Step 7: Commit**

```bash
composer lint && composer test
git add -A
git commit -m "feat(portfolio): owners invite, edit and revoke managers; manager invite acceptance"
```

---

### Task 9 (8b): Manager management pages

**Files:**
- Create: `resources/js/types/managers.ts`, `resources/js/components/manager-access-fields.tsx`, `resources/js/pages/managers/index.tsx`, `resources/js/pages/managers/create.tsx`, `resources/js/pages/managers/edit.tsx`, `tests/Feature/Portfolio/ManagerPagesTest.php`
- Modify: `resources/js/types/index.ts`
- Test: `tests/Feature/Portfolio/ManagerPagesTest.php`

**Interfaces:**
- Consumes: Inertia responses from Task 8 (`managers/index`, `managers/create`, `managers/edit` props), routes `managers.*`, `manager-invites.*`, `ConfirmAction`, `InputError`, `Heading`.
- Produces:
  - TS types `ManagerRow`, `ManagerInviteRow`, `ManagerAccess`, `ManagerFormOptions` (re-exported from `@/types`)
  - `ManagerAccessFields({ properties, permissions, scopes, defaults, errors })`: scope radios, property checkboxes (`property_ids[]`, only when scope is `selected`), permission checkboxes (`permissions[]`)
  - Pages `managers/index` (active managers with Edit/Remove, pending invites with Resend/Cancel), `managers/create` (phone, email, access fields), `managers/edit` (access fields)

- [ ] **Step 1: Write failing test**

`tests/Feature/Portfolio/ManagerPagesTest.php`:

```php
<?php

namespace Tests\Feature\Portfolio;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\CreatesLandlords;
use Tests\Concerns\CreatesManagers;
use Tests\TestCase;

class ManagerPagesTest extends TestCase
{
    use CreatesLandlords, CreatesManagers, RefreshDatabase;

    public function test_manager_pages_render(): void
    {
        $landlord = $this->createLandlord();
        $assignment = $this->createManager($landlord);
        $owner = $landlord->owner;

        $this->actingAs($owner)->get(route('managers.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->component('managers/index'));
        $this->actingAs($owner)->get(route('managers.create'))
            ->assertInertia(fn (AssertableInertia $page) => $page->component('managers/create'));
        $this->actingAs($owner)->get(route('managers.edit', $assignment))
            ->assertInertia(fn (AssertableInertia $page) => $page->component('managers/edit'));
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Feature/Portfolio/ManagerPagesTest.php`
Expected: FAIL: Inertia reports that the page component file `managers/index` does not exist (`inertia.testing.ensure_pages_exist` is on).

- [ ] **Step 3: Types, access fields component, pages**

`resources/js/types/managers.ts`:

```ts
import type { Option } from './portfolio';

export type ManagerRow = {
    id: number;
    name: string;
    phone: string;
    scope_label: string;
    property_names: string[];
    permission_labels: string[];
};

export type ManagerInviteRow = {
    id: number;
    phone: string;
    scope_label: string;
    sent_on: string | null;
    expires_on: string;
    expired: boolean;
};

export type ManagerAccess = {
    scope: string;
    property_ids: number[];
    permissions: string[];
};

export type ManagerFormOptions = {
    properties: { id: number; name: string }[];
    permissions: Option[];
    scopes: Option[];
};
```

In `resources/js/types/index.ts` add:

```ts
export type * from './managers';
```

`resources/js/components/manager-access-fields.tsx`:

```tsx
import { useState } from 'react';
import InputError from '@/components/input-error';
import type { ManagerAccess, ManagerFormOptions } from '@/types';

type Props = ManagerFormOptions & {
    defaults: ManagerAccess;
    errors: Record<string, string | undefined>;
};

export default function ManagerAccessFields({
    properties,
    permissions,
    scopes,
    defaults,
    errors,
}: Props) {
    const [scope, setScope] = useState(defaults.scope);

    return (
        <>
            <fieldset className="grid gap-2">
                <legend className="mb-2 text-sm font-medium">
                    Which properties?
                </legend>
                {scopes.map((option) => (
                    <label
                        key={option.value}
                        className="flex items-center gap-2 text-sm"
                    >
                        <input
                            type="radio"
                            name="scope"
                            value={option.value}
                            checked={scope === option.value}
                            onChange={() => setScope(option.value)}
                        />
                        {option.label}
                    </label>
                ))}
                <InputError message={errors.scope} />
            </fieldset>

            {scope === 'selected' && (
                <fieldset className="grid gap-2">
                    <legend className="mb-2 text-sm font-medium">
                        Properties
                    </legend>
                    {properties.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            Add a property first.
                        </p>
                    ) : (
                        properties.map((property) => (
                            <label
                                key={property.id}
                                className="flex items-center gap-2 text-sm"
                            >
                                <input
                                    type="checkbox"
                                    name="property_ids[]"
                                    value={property.id}
                                    defaultChecked={defaults.property_ids.includes(
                                        property.id,
                                    )}
                                />
                                {property.name}
                            </label>
                        ))
                    )}
                    <InputError
                        message={errors.property_ids ?? errors['property_ids.0']}
                    />
                </fieldset>
            )}

            <fieldset className="grid gap-2">
                <legend className="mb-2 text-sm font-medium">
                    What can they do?
                </legend>
                <p className="text-sm text-muted-foreground">
                    Managers can always view the properties and units they
                    cover. Deleting records, payouts and managing managers stay
                    with you.
                </p>
                {permissions.map((permission) => (
                    <label
                        key={permission.value}
                        className="flex items-center gap-2 text-sm"
                    >
                        <input
                            type="checkbox"
                            name="permissions[]"
                            value={permission.value}
                            defaultChecked={defaults.permissions.includes(
                                permission.value,
                            )}
                        />
                        {permission.label}
                    </label>
                ))}
                <InputError
                    message={errors.permissions ?? errors['permissions.0']}
                />
            </fieldset>
        </>
    );
}
```

`resources/js/pages/managers/index.tsx`:

```tsx
import { Form, Head, Link } from '@inertiajs/react';
import ConfirmAction from '@/components/confirm-action';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { destroy as destroyInvite, resend } from '@/routes/manager-invites';
import { create, destroy, edit, index } from '@/routes/managers';
import type { ManagerInviteRow, ManagerRow } from '@/types';

type Props = { managers: ManagerRow[]; invites: ManagerInviteRow[] };

export default function ManagersIndex({ managers, invites }: Props) {
    return (
        <>
            <Head title="Managers" />
            <div className="space-y-8 p-4">
                <div className="flex items-start justify-between gap-4">
                    <Heading
                        title="Managers"
                        description="People who help you run your properties"
                    />
                    <Button asChild>
                        <Link href={create()}>Invite manager</Link>
                    </Button>
                </div>

                <section className="space-y-2">
                    <h2 className="text-lg font-semibold">Active managers</h2>
                    {managers.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            No managers yet.
                        </p>
                    ) : (
                        <table className="w-full text-left text-sm">
                            <thead className="border-b text-muted-foreground">
                                <tr>
                                    <th className="py-2 font-medium">Name</th>
                                    <th className="py-2 font-medium">Covers</th>
                                    <th className="py-2 font-medium">
                                        Can
                                    </th>
                                    <th className="py-2 font-medium" />
                                </tr>
                            </thead>
                            <tbody>
                                {managers.map((manager) => (
                                    <tr key={manager.id} className="border-b">
                                        <td className="py-2">
                                            <div className="font-medium">
                                                {manager.name}
                                            </div>
                                            <div className="text-muted-foreground">
                                                {manager.phone}
                                            </div>
                                        </td>
                                        <td className="py-2">
                                            {manager.scope_label}
                                            {manager.property_names.length >
                                                0 && (
                                                <div className="text-muted-foreground">
                                                    {manager.property_names.join(
                                                        ', ',
                                                    )}
                                                </div>
                                            )}
                                        </td>
                                        <td className="py-2">
                                            {manager.permission_labels
                                                .length === 0
                                                ? 'View only'
                                                : manager.permission_labels.join(
                                                      ', ',
                                                  )}
                                        </td>
                                        <td className="space-x-2 py-2 text-right whitespace-nowrap">
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                asChild
                                            >
                                                <Link href={edit(manager.id)}>
                                                    Edit
                                                </Link>
                                            </Button>
                                            <ConfirmAction
                                                form={destroy.form(manager.id)}
                                                triggerLabel="Remove"
                                                triggerSize="sm"
                                                title="Remove this manager?"
                                                description={`${manager.name} loses access to your properties immediately.`}
                                                confirmLabel="Remove access"
                                                testId={`remove-manager-${manager.id}`}
                                            />
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    )}
                </section>

                <section className="space-y-2">
                    <h2 className="text-lg font-semibold">Pending invites</h2>
                    {invites.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            No pending invites.
                        </p>
                    ) : (
                        <table className="w-full text-left text-sm">
                            <thead className="border-b text-muted-foreground">
                                <tr>
                                    <th className="py-2 font-medium">Phone</th>
                                    <th className="py-2 font-medium">Covers</th>
                                    <th className="py-2 font-medium">Status</th>
                                    <th className="py-2 font-medium" />
                                </tr>
                            </thead>
                            <tbody>
                                {invites.map((invite) => (
                                    <tr key={invite.id} className="border-b">
                                        <td className="py-2">{invite.phone}</td>
                                        <td className="py-2">
                                            {invite.scope_label}
                                        </td>
                                        <td className="py-2">
                                            {invite.expired ? (
                                                <Badge variant="outline">
                                                    Expired
                                                </Badge>
                                            ) : (
                                                <span className="text-muted-foreground">
                                                    Sent {invite.sent_on},
                                                    expires {invite.expires_on}
                                                </span>
                                            )}
                                        </td>
                                        <td className="space-x-2 py-2 text-right whitespace-nowrap">
                                            <Form
                                                {...resend.form(invite.id)}
                                                className="inline"
                                            >
                                                {({ processing }) => (
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        disabled={processing}
                                                    >
                                                        Resend
                                                    </Button>
                                                )}
                                            </Form>
                                            <ConfirmAction
                                                form={destroyInvite.form(
                                                    invite.id,
                                                )}
                                                triggerLabel="Cancel"
                                                triggerSize="sm"
                                                title="Cancel this invite?"
                                                description={`The link sent to ${invite.phone} will stop working.`}
                                                confirmLabel="Cancel invite"
                                                testId={`cancel-invite-${invite.id}`}
                                            />
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    )}
                </section>
            </div>
        </>
    );
}

ManagersIndex.layout = {
    breadcrumbs: [{ title: 'Managers', href: index() }],
};
```

`resources/js/pages/managers/create.tsx`:

```tsx
import { Form, Head } from '@inertiajs/react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import ManagerAccessFields from '@/components/manager-access-fields';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { index, store } from '@/routes/managers';
import type { ManagerFormOptions } from '@/types';

export default function ManagersCreate(options: ManagerFormOptions) {
    return (
        <>
            <Head title="Invite manager" />
            <div className="max-w-xl space-y-6 p-4">
                <Heading
                    title="Invite manager"
                    description="We will text them a link. The link works for 7 days."
                />
                <Form {...store.form()} className="space-y-6">
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="phone">Phone number</Label>
                                <Input
                                    id="phone"
                                    name="phone"
                                    type="tel"
                                    required
                                    placeholder="0803 123 4567"
                                />
                                <InputError message={errors.phone} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="email">Email (optional)</Label>
                                <Input id="email" name="email" type="email" />
                                <InputError message={errors.email} />
                            </div>
                            <ManagerAccessFields
                                {...options}
                                defaults={{
                                    scope: 'selected',
                                    property_ids: [],
                                    permissions: ['tenants.view'],
                                }}
                                errors={errors}
                            />
                            <Button disabled={processing}>Send invite</Button>
                        </>
                    )}
                </Form>
            </div>
        </>
    );
}

ManagersCreate.layout = {
    breadcrumbs: [{ title: 'Managers', href: index() }],
};
```

`resources/js/pages/managers/edit.tsx`:

```tsx
import { Form, Head } from '@inertiajs/react';
import Heading from '@/components/heading';
import ManagerAccessFields from '@/components/manager-access-fields';
import { Button } from '@/components/ui/button';
import { index, update } from '@/routes/managers';
import type { ManagerAccess, ManagerFormOptions } from '@/types';

type Props = ManagerFormOptions & {
    manager: ManagerAccess & { id: number; name: string; phone: string };
};

export default function ManagersEdit({ manager, ...options }: Props) {
    return (
        <>
            <Head title={`Edit ${manager.name}`} />
            <div className="max-w-xl space-y-6 p-4">
                <Heading title={`Edit ${manager.name}`} description={manager.phone} />
                <Form {...update.form(manager.id)} className="space-y-6">
                    {({ processing, errors }) => (
                        <>
                            <ManagerAccessFields
                                {...options}
                                defaults={manager}
                                errors={errors}
                            />
                            <Button disabled={processing}>Save changes</Button>
                        </>
                    )}
                </Form>
            </div>
        </>
    );
}

ManagersEdit.layout = {
    breadcrumbs: [{ title: 'Managers', href: index() }],
};
```

- [ ] **Step 4: Run tests and build**

Run: `php artisan test tests/Feature/Portfolio && npm run check:fix && npm run build && npm run types:check`
Expected: PASS, no oxlint/oxfmt/tsc errors.

- [ ] **Step 5: Commit**

```bash
composer lint && composer test
npm run check:fix && npm run build && npm run types:check
git add -A
git commit -m "feat(ui): manager management pages"
```

---

### Task 10: Tenant account linking and "My homes"

**Files:**
- Create: `app/Modules/Tenancy/Invites/TenantInviteHandler.php`, `app/Modules/Tenancy/Http/Controllers/TenantInviteController.php`, `app/Modules/Tenancy/Http/Controllers/MyHomesController.php`, `app/Modules/Tenancy/routes-tenant.php`, `resources/js/pages/tenant/homes.tsx`
- Modify: `app/Modules/Tenancy/TenancyServiceProvider.php`, `app/Modules/Tenancy/routes.php`, `app/Modules/Tenancy/Policies/TenantPolicy.php`, `app/Modules/Tenancy/Http/Controllers/TenantController.php`, `app/Http/Controllers/DashboardController.php`, `resources/js/types/portfolio.ts`, `resources/js/pages/tenants/show.tsx`, `tests/Feature/RouteInventoryTest.php`
- Test: `tests/Feature/Tenancy/TenantLinkingTest.php`, `tests/Feature/RouteInventoryTest.php`

**Interfaces:**
- Consumes: `InviteService::create()/revoke()`, `InviteHandlers::register()`, `InviteHandler`, `InviteUnavailableException`, `Invite::TARGET_TENANT`, `InviteStatus`, `AuditLogger::record()`, `TenantPolicy::update()`, `Lease`, `LeaseStatus::label()`, `Role::Tenant`.
- Produces:
  - `TenantInviteHandler` (registered for `Role::Tenant`): `describe()` = `see your tenancy with {display_name}`; `accept()` locks the target tenant (same landlord), refuses if the tenant's current phone differs from the invite phone (`This invite is no longer valid.`), if linked to another user, or if the user is already linked to another tenant of this landlord; sets `tenants.user_id`, audits `tenant.linked`
  - `TenantPolicy::invite(User, Tenant): bool` = tenant is offline AND `update` allowed (`tenants.edit` + visible)
  - Routes (landlord middleware): `tenants.invite.store` POST `/tenants/{tenant}/invite` (`throttle:10,1`; creates or re-issues the invite, audits `tenant.invited` via `AuditLogger` for owners and managers), `tenants.invite.destroy` DELETE `/tenants/{tenant}/invite` (revokes open invites, audits `tenant.invite_revoked` for owners and managers)
  - `TenantController::update` revokes the tenant's open invites when the phone changes
  - `TenancyServiceProvider::TENANT_MIDDLEWARE = ['web', 'auth', 'phone.verified', 'active.role:tenant']`; route `tenant.homes` GET `/my-homes` renders `tenant/homes` with `homes: list<{lease_id, landlord_name, property_name, property_address, unit_label, starts_on, ends_on, rent: Money, period_label, status, status_label}>` scoped strictly by `tenants.user_id`
  - `DashboardController` redirects active role tenant to `tenant.homes`
  - `RouteInventoryTest::OUTSIDE_LANDLORD_CONTEXT` gains `MyHomesController::class => 'active.role:tenant'`
  - `tenants/show` props gain `invite: {sent_on: string|null, expires_on: string, expired: boolean} | null` and `can.invite: bool`; TS type `TenantInvite`

- [ ] **Step 1: Write failing tests**

`tests/Feature/Tenancy/TenantLinkingTest.php`:

```php
<?php

namespace Tests\Feature\Tenancy;

use App\Models\User;
use App\Modules\Admin\Models\AuditLog;
use App\Modules\Identity\Enums\Role;
use App\Modules\Identity\Invites\AcceptInvite;
use App\Modules\Identity\Invites\InviteService;
use App\Modules\Identity\Invites\InviteUnavailableException;
use App\Modules\Identity\Models\Invite;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Enums\ManagerScope;
use App\Modules\Portfolio\Models\Landlord;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\CreatesLandlords;
use Tests\Concerns\CreatesManagers;
use Tests\TestCase;

class TenantLinkingTest extends TestCase
{
    use CreatesLandlords, CreatesManagers, RefreshDatabase;

    private const PHONE = '+2348051234567';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-03-01 10:00:00', 'Africa/Lagos'));
    }

    /**
     * @return array{Landlord, Tenant}
     */
    private function offlineTenantWithLease(?Landlord $landlord = null, string $propertyName = 'Palm Court'): array
    {
        $landlord ??= $this->createLandlord();
        $unit = Unit::factory()
            ->for(Property::factory()->for($landlord)->state(['name' => $propertyName]))
            ->create(['label' => 'Flat 1']);
        $tenant = Tenant::factory()->for($landlord)->create(['name' => 'Ngozi', 'phone' => self::PHONE]);
        Lease::factory()->for($unit)->for($tenant)->create(['starts_on' => '2027-01-01', 'ends_on' => '2027-12-31']);

        return [$landlord, $tenant];
    }

    private function inviteFor(Tenant $tenant, User $inviter): string
    {
        app(InviteService::class)->create($inviter, $tenant->landlord_id, Role::Tenant, $tenant->phone, null, Invite::TARGET_TENANT, $tenant->id);

        return (string) $this->sms->lastInviteTokenFor($tenant->phone);
    }

    public function test_owner_invites_an_offline_tenant_by_sms(): void
    {
        [$landlord, $tenant] = $this->offlineTenantWithLease();

        $this->actingAs($landlord->owner)->post(route('tenants.invite.store', $tenant))
            ->assertRedirect(route('tenants.show', $tenant));

        $invite = Invite::query()->firstOrFail();
        $this->assertSame(Role::Tenant, $invite->role);
        $this->assertSame(Invite::TARGET_TENANT, $invite->target_type);
        $this->assertSame($tenant->id, $invite->target_id);
        $this->assertSame(self::PHONE, $invite->phone);
        $this->assertStringContainsString("see your tenancy with {$landlord->display_name}", $this->sms->sent[0]['message']);
        $log = AuditLog::query()->where('action', 'tenant.invited')->firstOrFail();
        $this->assertSame($landlord->owner_user_id, $log->actor_user_id);
        $this->assertSame($landlord->id, $log->landlord_id);

        $this->actingAs($landlord->owner)->get(route('tenants.show', $tenant))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('can.invite', true)
                ->where('invite.expires_on', '2027-03-08')
                ->where('invite.expired', false));
    }

    public function test_manager_needs_tenants_edit_and_visibility_to_invite(): void
    {
        [$landlord, $tenant] = $this->offlineTenantWithLease();
        $elsewhere = Property::factory()->for($landlord)->create();
        $viewer = $this->createManager($landlord, ManagerScope::All, [LandlordPermission::TenantsView])->manager;
        $outOfScope = $this->createManager($landlord, ManagerScope::Selected, [LandlordPermission::TenantsView, LandlordPermission::TenantsEdit], [$elsewhere])->manager;
        $editor = $this->createManager($landlord, ManagerScope::All, [LandlordPermission::TenantsView, LandlordPermission::TenantsEdit])->manager;

        $this->actingAs($viewer)->post(route('tenants.invite.store', $tenant))->assertForbidden();
        $this->actingAs($viewer)->get(route('tenants.show', $tenant))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.invite', false));
        $this->actingAs($outOfScope)->post(route('tenants.invite.store', $tenant))->assertForbidden();
        $this->actingAs($editor)->post(route('tenants.invite.store', $tenant))->assertRedirect(route('tenants.show', $tenant));
        $this->actingAs($editor)->delete(route('tenants.invite.destroy', $tenant))->assertRedirect(route('tenants.show', $tenant));

        $log = AuditLog::query()->where('action', 'tenant.invited')->firstOrFail();
        $this->assertSame($editor->id, $log->actor_user_id);
        $this->assertSame($landlord->id, $log->landlord_id);
        $this->assertSame(1, AuditLog::query()->where('action', 'tenant.invite_revoked')->count());
    }

    public function test_linked_tenant_cannot_be_invited(): void
    {
        [$landlord, $tenant] = $this->offlineTenantWithLease();
        $tenant->forceFill(['user_id' => User::factory()->create()->id])->save();

        $this->actingAs($landlord->owner)->post(route('tenants.invite.store', $tenant))->assertForbidden();
    }

    public function test_new_user_registers_from_a_tenant_invite_and_sees_their_home(): void
    {
        [$landlord, $tenant] = $this->offlineTenantWithLease();
        $token = $this->inviteFor($tenant, $landlord->owner);

        $this->post(route('invites.register.store', $token), [
            'name' => 'Ngozi Eze', 'password' => 'password', 'password_confirmation' => 'password',
        ])->assertRedirect(route('phone.verification.notice'));
        $this->post(route('phone.verification.verify'), ['code' => (string) $this->sms->lastCodeFor(self::PHONE)]);
        $this->post(route('invites.accept', $token))->assertRedirect(route('dashboard'));

        $user = User::query()->where('phone', self::PHONE)->firstOrFail();
        $this->assertSame($user->id, $tenant->fresh()?->user_id);
        $this->assertSame(['tenant'], $user->getRoleNames()->all());
        $this->assertSame(Role::Tenant, $user->activeRole());
        $this->assertDatabaseMissing('landlords', ['owner_user_id' => $user->id]);
        $this->assertSame(1, AuditLog::query()->where('action', 'tenant.linked')->where('landlord_id', $landlord->id)->count());

        $this->get(route('dashboard'))->assertRedirect(route('tenant.homes'));
        $this->get(route('tenant.homes'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('tenant/homes')
                ->has('homes', 1)
                ->where('homes.0.landlord_name', $landlord->display_name)
                ->where('homes.0.property_name', 'Palm Court')
                ->where('homes.0.unit_label', 'Flat 1')
                ->where('homes.0.starts_on', '2027-01-01')
                ->where('homes.0.rent.amount', 120000000)
                ->where('homes.0.status_label', 'Active'));
    }

    public function test_one_user_can_be_a_tenant_of_several_landlords(): void
    {
        [$first, $firstTenant] = $this->offlineTenantWithLease(null, 'Palm Court');
        [$second, $secondTenant] = $this->offlineTenantWithLease($this->createLandlord(), 'Lekki Gardens');
        $user = User::factory()->create(['phone' => self::PHONE]);

        foreach ([[$firstTenant, $first], [$secondTenant, $second]] as [$tenant, $landlord]) {
            $token = $this->inviteFor($tenant, $landlord->owner);
            $this->actingAs($user)->post(route('invites.accept', $token))->assertRedirect(route('dashboard'));
        }

        $this->actingAs($user)->get(route('tenant.homes'))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('homes', 2));
    }

    public function test_my_homes_is_scoped_to_the_linked_user_and_tenant_role(): void
    {
        [$landlord, $tenant] = $this->offlineTenantWithLease();
        $user = User::factory()->create();
        $user->assignRole(Role::Tenant->value);
        $user->switchRole(Role::Tenant);
        $tenant->forceFill(['user_id' => $user->id])->save();
        $someoneElse = Tenant::factory()->for($landlord)->create(['user_id' => User::factory()->create()->id]);
        Lease::factory()->for(Unit::factory()->for(Property::factory()->for($landlord)))->for($someoneElse)->create();

        $this->actingAs($user)->get(route('tenant.homes'))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('homes', 1)->where('homes.0.property_name', 'Palm Court'));
        $this->actingAs($user)->get(route('properties.index'))->assertForbidden();
        $this->actingAs($landlord->owner)->get(route('tenant.homes'))->assertForbidden();
    }

    public function test_cancelled_invite_cannot_be_accepted(): void
    {
        [$landlord, $tenant] = $this->offlineTenantWithLease();
        $user = User::factory()->create(['phone' => self::PHONE]);
        $this->actingAs($landlord->owner)->post(route('tenants.invite.store', $tenant));
        $token = (string) $this->sms->lastInviteTokenFor(self::PHONE);
        $this->actingAs($landlord->owner)->delete(route('tenants.invite.destroy', $tenant))
            ->assertRedirect(route('tenants.show', $tenant));

        $this->actingAs($user)->from(route('invites.show', $token))->post(route('invites.accept', $token))
            ->assertSessionHasErrors(['invite' => 'This invite was cancelled.']);
        $this->assertNull($tenant->fresh()?->user_id);
    }

    public function test_correcting_the_tenant_phone_invalidates_the_old_invite(): void
    {
        [$landlord, $tenant] = $this->offlineTenantWithLease();
        $wrongPerson = User::factory()->create(['phone' => self::PHONE]);
        $this->actingAs($landlord->owner)->post(route('tenants.invite.store', $tenant));
        $oldToken = (string) $this->sms->lastInviteTokenFor(self::PHONE);

        $this->actingAs($landlord->owner)->put(route('tenants.update', $tenant), [
            'name' => $tenant->name, 'phone' => '0805 999 0000',
        ])->assertRedirect(route('tenants.show', $tenant));
        $this->actingAs($landlord->owner)->post(route('tenants.invite.store', $tenant))
            ->assertRedirect(route('tenants.show', $tenant));

        $this->assertNotNull($this->sms->lastInviteTokenFor('+2348059990000'));
        $this->assertSame(1, Invite::query()->whereNull('revoked_at')->count());
        $this->actingAs($wrongPerson)->from(route('invites.show', $oldToken))->post(route('invites.accept', $oldToken))
            ->assertSessionHasErrors(['invite' => 'This invite was cancelled.']);
        $this->assertNull($tenant->fresh()?->user_id);
    }

    public function test_invite_is_refused_when_the_tenant_phone_no_longer_matches(): void
    {
        [$landlord, $tenant] = $this->offlineTenantWithLease();
        $user = User::factory()->create(['phone' => self::PHONE]);
        $token = $this->inviteFor($tenant, $landlord->owner);
        $tenant->forceFill(['phone' => '+2348059990000'])->save();

        $this->expectException(InviteUnavailableException::class);
        $this->expectExceptionMessage('This invite is no longer valid.');

        app(AcceptInvite::class)->handle(Invite::query()->firstOrFail(), $token, $user);
    }

    public function test_tenant_record_linked_to_another_account_refuses_the_invite(): void
    {
        [$landlord, $tenant] = $this->offlineTenantWithLease();
        $user = User::factory()->create(['phone' => self::PHONE]);
        $token = $this->inviteFor($tenant, $landlord->owner);
        $tenant->forceFill(['user_id' => User::factory()->create()->id])->save();

        $this->expectException(InviteUnavailableException::class);
        $this->expectExceptionMessage('This tenant record is already linked to another account.');

        app(AcceptInvite::class)->handle(Invite::query()->firstOrFail(), $token, $user);
    }
}
```

In `tests/Feature/RouteInventoryTest.php` add the import `use App\Modules\Tenancy\Http\Controllers\MyHomesController;` and replace:

```php
        LandlordContextController::class => 'active.role:manager',
    ];
```

with:

```php
        LandlordContextController::class => 'active.role:manager',
        MyHomesController::class => 'active.role:tenant',
    ];
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test tests/Feature/Tenancy/TenantLinkingTest.php tests/Feature/RouteInventoryTest.php`
Expected: FAIL with `Route [tenants.invite.store] not defined.` and `No invite handler is registered for role [tenant].`

- [ ] **Step 3: Handler, policy, provider, routes**

`app/Modules/Tenancy/Invites/TenantInviteHandler.php`:

```php
<?php

namespace App\Modules\Tenancy\Invites;

use App\Models\User;
use App\Modules\Admin\Audit\AuditLogger;
use App\Modules\Identity\Contracts\InviteHandler;
use App\Modules\Identity\Invites\InviteUnavailableException;
use App\Modules\Identity\Models\Invite;
use App\Modules\Portfolio\Models\Landlord;
use App\Modules\Tenancy\Models\Tenant;

final class TenantInviteHandler implements InviteHandler
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function describe(Invite $invite): string
    {
        $name = Landlord::query()->whereKey($invite->landlord_id)->value('display_name');

        return 'see your tenancy with '.(is_string($name) ? $name : 'your landlord');
    }

    public function accept(Invite $invite, User $user): void
    {
        $tenant = $invite->target_type === Invite::TARGET_TENANT && $invite->target_id !== null
            ? Tenant::query()
                ->whereKey($invite->target_id)
                ->where('landlord_id', $invite->landlord_id)
                ->lockForUpdate()
                ->first()
            : null;

        if ($tenant === null || $tenant->phone !== $invite->phone) {
            // The tenant's phone was corrected after the invite went out: the old recipient must not link.
            throw new InviteUnavailableException('This invite is no longer valid.');
        }

        if ($tenant->user_id === $user->id) {
            return;
        }

        if ($tenant->user_id !== null) {
            throw new InviteUnavailableException('This tenant record is already linked to another account.');
        }

        $linkedElsewhere = Tenant::query()
            ->where('landlord_id', $invite->landlord_id)
            ->where('user_id', $user->id)
            ->exists();

        if ($linkedElsewhere) {
            throw new InviteUnavailableException('Your account is already linked to another tenant record for this landlord.');
        }

        $tenant->forceFill(['user_id' => $user->id])->save();

        $this->audit->record('tenant.linked', $tenant, after: [
            'user_id' => $user->id,
            'invite_id' => $invite->id,
        ], landlordId: $invite->landlord_id);
    }
}
```

In `app/Modules/Tenancy/Policies/TenantPolicy.php` add after `delete()`:

```php
    /**
     * Send (or re-send / cancel) an invite to link an offline tenant to an Ibudo account.
     */
    public function invite(User $user, Tenant $tenant): bool
    {
        return $tenant->isOffline() && $this->update($user, $tenant);
    }
```

Replace `app/Modules/Tenancy/TenancyServiceProvider.php` with:

```php
<?php

namespace App\Modules\Tenancy;

use App\Modules\Identity\Enums\Role;
use App\Modules\Identity\Invites\InviteHandlers;
use App\Modules\Portfolio\Contracts\UnitOccupancy;
use App\Modules\Portfolio\PortfolioServiceProvider;
use App\Modules\Tenancy\Console\SyncLeaseStatuses;
use App\Modules\Tenancy\Invites\TenantInviteHandler;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Policies\LeasePolicy;
use App\Modules\Tenancy\Policies\TenantPolicy;
use App\Modules\Tenancy\Queries\LeaseUnitOccupancy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class TenancyServiceProvider extends ServiceProvider
{
    /** @var list<string> */
    public const TENANT_MIDDLEWARE = ['web', 'auth', 'phone.verified', 'active.role:tenant'];

    public function register(): void
    {
        $this->app->bind(UnitOccupancy::class, LeaseUnitOccupancy::class);
    }

    public function boot(): void
    {
        Gate::policy(Tenant::class, TenantPolicy::class);
        Gate::policy(Lease::class, LeasePolicy::class);

        $this->app->make(InviteHandlers::class)->register(Role::Tenant, TenantInviteHandler::class);

        if ($this->app->runningInConsole()) {
            $this->commands([SyncLeaseStatuses::class]);
        }

        Route::middleware(PortfolioServiceProvider::LANDLORD_MIDDLEWARE)->group(__DIR__.'/routes.php');
        Route::middleware(self::TENANT_MIDDLEWARE)->group(__DIR__.'/routes-tenant.php');
    }
}
```

Replace `app/Modules/Tenancy/routes.php` with:

```php
<?php

use App\Modules\Tenancy\Http\Controllers\LeaseController;
use App\Modules\Tenancy\Http\Controllers\TenantController;
use App\Modules\Tenancy\Http\Controllers\TenantInviteController;
use Illuminate\Support\Facades\Route;

// Landlord-context routes. The provider wraps this file in the landlord middleware stack.
Route::resource('tenants', TenantController::class);
Route::post('tenants/{tenant}/invite', [TenantInviteController::class, 'store'])
    ->middleware('throttle:10,1')
    ->name('tenants.invite.store');
Route::delete('tenants/{tenant}/invite', [TenantInviteController::class, 'destroy'])->name('tenants.invite.destroy');

Route::get('leases/create', [LeaseController::class, 'create'])->name('leases.create');
Route::post('leases', [LeaseController::class, 'store'])->name('leases.store');
Route::post('leases/{lease}/end', [LeaseController::class, 'end'])->name('leases.end');
```

`app/Modules/Tenancy/routes-tenant.php`:

```php
<?php

use App\Modules\Tenancy\Http\Controllers\MyHomesController;
use Illuminate\Support\Facades\Route;

// Tenant-role routes. Never behind landlord.context; scoped by tenants.user_id.
Route::get('my-homes', MyHomesController::class)->name('tenant.homes');
```

- [ ] **Step 4: Controllers**

`app/Modules/Tenancy/Http/Controllers/TenantInviteController.php`:

```php
<?php

namespace App\Modules\Tenancy\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Admin\Audit\AuditLogger;
use App\Modules\Identity\Enums\Role;
use App\Modules\Identity\Invites\InviteService;
use App\Modules\Identity\Models\Invite;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * Tenant invites are audited for owners and managers alike (AuditLogger, not ManagerAudit).
 */
class TenantInviteController extends Controller
{
    public function __construct(
        private readonly InviteService $invites,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Send the invite, or re-issue it (every earlier link for this tenant stops working).
     */
    public function store(Request $request, Tenant $tenant): RedirectResponse
    {
        Gate::authorize('invite', $tenant);

        /** @var User $user */
        $user = $request->user();
        $invite = $this->invites->create(
            $user,
            $tenant->landlord_id,
            Role::Tenant,
            $tenant->phone,
            $tenant->email,
            Invite::TARGET_TENANT,
            $tenant->id,
        );

        $this->audit->record('tenant.invited', $tenant, after: [
            'invite_id' => $invite->id,
            'phone' => $tenant->phone,
        ], landlordId: $tenant->landlord_id);

        Inertia::flash('toast', ['type' => 'success', 'message' => "Invite sent to {$tenant->phone}."]);

        return to_route('tenants.show', $tenant);
    }

    public function destroy(Tenant $tenant): RedirectResponse
    {
        Gate::authorize('invite', $tenant);

        $open = Invite::query()
            ->where('target_type', Invite::TARGET_TENANT)
            ->where('target_id', $tenant->id)
            ->whereNull('accepted_at')
            ->whereNull('revoked_at')
            ->get();

        foreach ($open as $invite) {
            $this->invites->revoke($invite);
        }

        $this->audit->record('tenant.invite_revoked', $tenant, after: [
            'invite_ids' => $open->modelKeys(),
        ], landlordId: $tenant->landlord_id);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Invite cancelled.']);

        return to_route('tenants.show', $tenant);
    }
}
```

`app/Modules/Tenancy/Http/Controllers/MyHomesController.php`:

```php
<?php

namespace App\Modules\Tenancy\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Read-only list of the signed-in tenant's tenancies across all landlords.
 */
class MyHomesController extends Controller
{
    public function __invoke(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        $homes = Lease::query()
            ->whereIn('leases.tenant_id', Tenant::query()->select('tenants.id')->where('tenants.user_id', $user->id))
            ->with(['tenant.landlord', 'unit.property'])
            ->orderByRaw("case leases.status when 'active' then 0 when 'upcoming' then 1 else 2 end")
            ->orderByDesc('leases.starts_on')
            ->get()
            ->map(fn (Lease $lease) => [
                'lease_id' => $lease->id,
                'landlord_name' => $lease->tenant->landlord->display_name,
                'property_name' => $lease->unit->property->name,
                'property_address' => $lease->unit->property->address,
                'unit_label' => $lease->unit->label,
                'starts_on' => $lease->starts_on->toDateString(),
                'ends_on' => $lease->ends_on->toDateString(),
                'rent' => $lease->rent,
                'period_label' => $lease->period->label(),
                'status' => $lease->status->value,
                'status_label' => $lease->status->label(),
            ]);

        return Inertia::render('tenant/homes', ['homes' => $homes]);
    }
}
```

In `app/Modules/Tenancy/Http/Controllers/TenantController.php` add the imports `use App\Modules\Identity\Enums\InviteStatus;` and `use App\Modules\Identity\Models\Invite;`, and in `show()` replace:

```php
            'can' => [
                'update' => Gate::allows('update', $tenant),
                'create_lease' => Gate::allows('create', Lease::class),
            ],
        ]);
    }
```

with:

```php
            'can' => [
                'update' => Gate::allows('update', $tenant),
                'create_lease' => Gate::allows('create', Lease::class),
                'invite' => Gate::allows('invite', $tenant),
            ],
            'invite' => $this->pendingInvite($tenant),
        ]);
    }

    /**
     * @return array{sent_on: string|null, expires_on: string, expired: bool}|null
     */
    private function pendingInvite(Tenant $tenant): ?array
    {
        $invite = Invite::query()
            ->where('target_type', Invite::TARGET_TENANT)
            ->where('target_id', $tenant->id)
            ->whereNull('accepted_at')
            ->whereNull('revoked_at')
            ->latest('updated_at')
            ->first();

        return $invite === null ? null : [
            'sent_on' => $invite->updated_at?->toDateString(),
            'expires_on' => $invite->expires_at->toDateString(),
            'expired' => $invite->status() === InviteStatus::Expired,
        ];
    }
```

Still in `TenantController.php`, add the import `use App\Modules\Identity\Invites\InviteService;`, replace the constructor:

```php
    public function __construct(
        private readonly CurrentLandlord $current,
        private readonly LandlordAccess $access,
        private readonly ManagerAudit $audit,
    ) {}
```

with:

```php
    public function __construct(
        private readonly CurrentLandlord $current,
        private readonly LandlordAccess $access,
        private readonly ManagerAudit $audit,
        private readonly InviteService $invites,
    ) {}
```

and in `update()` replace:

```php
        $before = $this->auditable($tenant);
        $tenant->update($request->validated());

        $this->audit->record($this->user($request), 'tenant.updated', $tenant, $before, $this->auditable($tenant));
```

with:

```php
        $before = $this->auditable($tenant);
        $tenant->update($request->validated());

        if ($tenant->wasChanged('phone')) {
            // An invite sent to the old number must not let its recipient link to this tenant.
            Invite::query()
                ->where('target_type', Invite::TARGET_TENANT)
                ->where('target_id', $tenant->id)
                ->whereNull('accepted_at')
                ->whereNull('revoked_at')
                ->get()
                ->each(fn (Invite $invite) => $this->invites->revoke($invite));
        }

        $this->audit->record($this->user($request), 'tenant.updated', $tenant, $before, $this->auditable($tenant));
```

In `app/Http/Controllers/DashboardController.php` replace:

```php
        if ($user instanceof User && ($role === Role::Landlord || $role === Role::Manager)) {
```

with:

```php
        if ($role === Role::Tenant) {
            return to_route('tenant.homes');
        }

        if ($user instanceof User && ($role === Role::Landlord || $role === Role::Manager)) {
```

- [ ] **Step 5: Frontend**

Append to `resources/js/types/portfolio.ts`:

```ts
export type TenantInvite = {
    sent_on: string | null;
    expires_on: string;
    expired: boolean;
};

export type Home = {
    lease_id: number;
    landlord_name: string;
    property_name: string;
    property_address: string;
    unit_label: string;
    starts_on: string;
    ends_on: string;
    rent: Money;
    period_label: string;
    status: 'upcoming' | 'active' | 'ended';
    status_label: string;
};
```

Replace `resources/js/pages/tenants/show.tsx` with:

```tsx
import { Form, Head, Link, usePage } from '@inertiajs/react';
import ConfirmAction from '@/components/confirm-action';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatMoney } from '@/lib/money';
import { create as createLease, end } from '@/routes/leases';
import { edit, index } from '@/routes/tenants';
import {
    destroy as destroyInvite,
    store as storeInvite,
} from '@/routes/tenants/invite';
import type { LeaseRow, TenantDetail, TenantInvite } from '@/types';

type Props = {
    tenant: TenantDetail;
    leases: LeaseRow[];
    invite: TenantInvite | null;
    can: { update: boolean; create_lease: boolean; invite: boolean };
};

const statusVariant = {
    active: 'default',
    upcoming: 'secondary',
    ended: 'outline',
} as const;

export default function TenantsShow({ tenant, leases, invite, can }: Props) {
    const { errors } = usePage().props;

    return (
        <>
            <Head title={tenant.name} />
            <div className="space-y-6 p-4">
                <div className="flex items-start justify-between gap-4">
                    <div className="space-y-2">
                        <Heading
                            title={tenant.name}
                            description={[tenant.phone, tenant.email]
                                .filter(Boolean)
                                .join(' · ')}
                        />
                        {tenant.has_account ? (
                            <Badge>On Ibudo</Badge>
                        ) : (
                            <Badge variant="outline">Offline</Badge>
                        )}
                    </div>
                    <div className="flex gap-2">
                        {can.create_lease && (
                            <Button asChild>
                                <Link
                                    href={createLease({
                                        query: { tenant_id: tenant.id },
                                    })}
                                >
                                    New lease
                                </Link>
                            </Button>
                        )}
                        {can.update && (
                            <Button variant="outline" asChild>
                                <Link href={edit(tenant.id)}>Edit</Link>
                            </Button>
                        )}
                    </div>
                </div>

                {can.invite && (
                    <section className="space-y-2 rounded-md border p-4">
                        <h2 className="font-semibold">Ibudo account</h2>
                        {invite ? (
                            <>
                                <p className="text-sm text-muted-foreground">
                                    {invite.expired
                                        ? `The invite expired on ${invite.expires_on}.`
                                        : `Invite sent ${invite.sent_on}, expires ${invite.expires_on}.`}
                                </p>
                                <div className="flex gap-2">
                                    <Form {...storeInvite.form(tenant.id)}>
                                        {({ processing }) => (
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                disabled={processing}
                                            >
                                                Send again
                                            </Button>
                                        )}
                                    </Form>
                                    <ConfirmAction
                                        form={destroyInvite.form(tenant.id)}
                                        triggerLabel="Cancel invite"
                                        triggerSize="sm"
                                        title="Cancel this invite?"
                                        description={`The link sent to ${tenant.phone} will stop working.`}
                                        confirmLabel="Cancel invite"
                                        testId="cancel-tenant-invite"
                                    />
                                </div>
                            </>
                        ) : (
                            <>
                                <p className="text-sm text-muted-foreground">
                                    Invite {tenant.name} to see their home on
                                    Ibudo. We will text a link to{' '}
                                    {tenant.phone}.
                                </p>
                                <Form {...storeInvite.form(tenant.id)}>
                                    {({ processing }) => (
                                        <Button
                                            size="sm"
                                            disabled={processing}
                                            data-test="invite-tenant"
                                        >
                                            Invite to Ibudo
                                        </Button>
                                    )}
                                </Form>
                            </>
                        )}
                    </section>
                )}

                <section className="space-y-4">
                    <h2 className="text-lg font-semibold">Leases</h2>
                    <InputError message={errors.lease} />
                    {leases.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            No leases yet.
                        </p>
                    ) : (
                        <table className="w-full text-left text-sm">
                            <thead className="border-b text-muted-foreground">
                                <tr>
                                    <th className="py-2 font-medium">Unit</th>
                                    <th className="py-2 font-medium">Period</th>
                                    <th className="py-2 font-medium">Rent</th>
                                    <th className="py-2 font-medium">Status</th>
                                    <th className="py-2 font-medium" />
                                </tr>
                            </thead>
                            <tbody>
                                {leases.map((lease) => (
                                    <tr key={lease.id} className="border-b">
                                        <td className="py-2">
                                            <div className="font-medium">
                                                {lease.unit_label}
                                            </div>
                                            <div className="text-muted-foreground">
                                                {lease.property_name}
                                            </div>
                                        </td>
                                        <td className="py-2">
                                            {lease.starts_on} to {lease.ends_on}
                                        </td>
                                        <td className="py-2">
                                            {formatMoney(lease.rent)}
                                            <div className="text-muted-foreground">
                                                {lease.period_label}
                                            </div>
                                        </td>
                                        <td className="py-2">
                                            <Badge
                                                variant={
                                                    statusVariant[lease.status]
                                                }
                                            >
                                                {lease.status_label}
                                            </Badge>
                                        </td>
                                        <td className="py-2 text-right">
                                            {lease.can_end &&
                                                lease.can_manage && (
                                                    <ConfirmAction
                                                        form={end.form(
                                                            lease.id,
                                                        )}
                                                        triggerLabel="End lease"
                                                        triggerSize="sm"
                                                        variant="outline"
                                                        title="End this lease?"
                                                        description={`Ends ${tenant.name}'s lease on ${lease.unit_label} (${lease.property_name}), scheduled to finish on ${lease.ends_on}. The unit becomes vacant today.`}
                                                        confirmLabel="End lease"
                                                        testId={`end-lease-${lease.id}`}
                                                    />
                                                )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    )}
                </section>
            </div>
        </>
    );
}

TenantsShow.layout = {
    breadcrumbs: [{ title: 'Tenants', href: index() }],
};
```

`resources/js/pages/tenant/homes.tsx`:

```tsx
import { Head } from '@inertiajs/react';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { formatMoney } from '@/lib/money';
import { homes as homesRoute } from '@/routes/tenant';
import type { Home } from '@/types';

const statusVariant = {
    active: 'default',
    upcoming: 'secondary',
    ended: 'outline',
} as const;

export default function MyHomes({ homes }: { homes: Home[] }) {
    return (
        <>
            <Head title="My homes" />
            <div className="space-y-6 p-4">
                <Heading
                    title="My homes"
                    description="Your tenancies on Ibudo"
                />
                {homes.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        No tenancies are linked to your account yet.
                    </p>
                ) : (
                    <div className="grid gap-4 md:grid-cols-2">
                        {homes.map((home) => (
                            <Card key={home.lease_id}>
                                <CardHeader className="pb-2">
                                    <CardTitle className="flex items-center justify-between gap-2 text-base">
                                        <span>
                                            {home.property_name} ·{' '}
                                            {home.unit_label}
                                        </span>
                                        <Badge
                                            variant={statusVariant[home.status]}
                                        >
                                            {home.status_label}
                                        </Badge>
                                    </CardTitle>
                                </CardHeader>
                                <CardContent className="space-y-1 text-sm">
                                    <p className="text-muted-foreground">
                                        {home.property_address}
                                    </p>
                                    <p>Landlord: {home.landlord_name}</p>
                                    <p>
                                        {home.starts_on} to {home.ends_on}
                                    </p>
                                    <p>
                                        {formatMoney(home.rent)} ·{' '}
                                        {home.period_label}
                                    </p>
                                </CardContent>
                            </Card>
                        ))}
                    </div>
                )}
            </div>
        </>
    );
}

MyHomes.layout = {
    breadcrumbs: [{ title: 'My homes', href: homesRoute() }],
};
```

- [ ] **Step 6: Run tests to verify they pass**

Run: `php artisan test tests/Feature/Tenancy/TenantLinkingTest.php && php artisan test`
Expected: PASS.

- [ ] **Step 7: Commit**

```bash
composer lint && composer test
npm run check:fix && npm run build && npm run types:check
git add -A
git commit -m "feat(tenancy): tenant account linking by invite and read-only My homes"
```

---

### Task 11: App shell (landlord switcher, role switcher, permission-gated sidebar) and route inventory

**Files:**
- Create: `resources/js/components/landlord-switcher.tsx`
- Modify: `resources/js/components/app-sidebar.tsx`, `resources/js/components/user-menu-content.tsx`, `tests/Feature/RouteInventoryTest.php`
- Test: `tests/Feature/RouteInventoryTest.php`

**Interfaces:**
- Consumes: shared props `auth: {user, roles, activeRole}` and `landlord: LandlordContext | null` (Task 3), routes `landlord-context.update`, `active-role.update`, `managers.index`, `tenant.homes`, `properties.index`, `tenants.index`, `dashboard`.
- Produces:
  - `LandlordSwitcher({ landlord }: { landlord: LandlordContext })`: dropdown in the sidebar header for active role manager; each item PUTs `landlord-context.update` with `landlord_id`
  - Sidebar: tenant sees `My homes`; landlord/manager see `Dashboard`, `Properties`; `Tenants` when owner role or `tenants.view` in `landlord.permissions`; `Managers` only for active role landlord
  - User menu: "Switch role" items (PUT `active-role.update` with `role`) for every other held role among landlord/manager/tenant
  - `RouteInventoryTest::test_phase_2b_routes_exist_with_their_guards()`: every Phase 2b route exists with its guards and throttles (the middleware-stack test and `OUTSIDE_LANDLORD_CONTEXT` map come from Tasks 3 and 10)

- [ ] **Step 1: Write failing test**

In `tests/Feature/RouteInventoryTest.php` (as left by Task 10) add this method after `test_landlord_module_routes_carry_the_full_middleware_stack()`:

```php
    public function test_phase_2b_routes_exist_with_their_guards(): void
    {
        $expected = [
            'managers.index' => ['landlord.context'],
            'managers.create' => ['landlord.context'],
            'managers.store' => ['landlord.context', 'throttle:10,1'],
            'managers.edit' => ['landlord.context'],
            'managers.update' => ['landlord.context'],
            'managers.destroy' => ['landlord.context'],
            'manager-invites.resend' => ['landlord.context', 'throttle:10,1'],
            'manager-invites.destroy' => ['landlord.context'],
            'tenants.invite.store' => ['landlord.context', 'throttle:10,1'],
            'tenants.invite.destroy' => ['landlord.context'],
            'landlord-context.edit' => ['auth', 'phone.verified', 'active.role:manager'],
            'landlord-context.update' => ['auth', 'phone.verified', 'active.role:manager'],
            'tenant.homes' => ['auth', 'phone.verified', 'active.role:tenant'],
            'invites.show' => ['throttle:30,1'],
            'invites.accept' => ['auth', 'phone.verified', 'throttle:10,1'],
            'invites.register' => ['guest', 'throttle:30,1'],
            'invites.register.store' => ['guest', 'throttle:6,1'],
        ];

        foreach ($expected as $name => $middleware) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, "Route [{$name}] is missing");

            foreach ($middleware as $required) {
                $this->assertContains($required, $route->gatherMiddleware(), "{$name} is missing {$required}");
            }
        }

        $this->assertNotContains('auth', Route::getRoutes()->getByName('invites.show')?->gatherMiddleware() ?? []);
    }
```

- [ ] **Step 2: Run test**

Run: `php artisan test tests/Feature/RouteInventoryTest.php`
Expected: PASS (Tasks 3, 7, 8 and 10 added these routes; this is the phase-wide regression guard: a missing route or guard fails with the route name and the missing middleware).

- [ ] **Step 3: Landlord switcher, sidebar, role switcher**

`resources/js/components/landlord-switcher.tsx`:

```tsx
import { Link } from '@inertiajs/react';
import { Check, ChevronsUpDown } from 'lucide-react';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { update } from '@/routes/landlord-context';
import type { LandlordContext } from '@/types';

export function LandlordSwitcher({ landlord }: { landlord: LandlordContext }) {
    return (
        <SidebarMenu>
            <SidebarMenuItem>
                <DropdownMenu>
                    <DropdownMenuTrigger asChild>
                        <SidebarMenuButton data-test="landlord-switcher">
                            <span className="truncate">
                                {landlord.display_name}
                            </span>
                            <ChevronsUpDown className="ml-auto size-4" />
                        </SidebarMenuButton>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="start" className="min-w-56">
                        <DropdownMenuLabel>Acting for</DropdownMenuLabel>
                        {landlord.accessible.map((item) => (
                            <DropdownMenuItem key={item.id} asChild>
                                <Link
                                    href={update()}
                                    method="put"
                                    data={{ landlord_id: item.id }}
                                    as="button"
                                    className="flex w-full cursor-pointer items-center"
                                    data-test={`switch-landlord-${item.id}`}
                                >
                                    <span className="truncate">
                                        {item.display_name}
                                    </span>
                                    {item.id === landlord.id && (
                                        <Check className="ml-auto size-4" />
                                    )}
                                </Link>
                            </DropdownMenuItem>
                        ))}
                    </DropdownMenuContent>
                </DropdownMenu>
            </SidebarMenuItem>
        </SidebarMenu>
    );
}
```

Replace `resources/js/components/app-sidebar.tsx` with:

```tsx
import { Link, usePage } from '@inertiajs/react';
import { Building2, House, LayoutGrid, UserCog, Users } from 'lucide-react';
import AppLogo from '@/components/app-logo';
import { LandlordSwitcher } from '@/components/landlord-switcher';
import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { dashboard } from '@/routes';
import { index as managersIndex } from '@/routes/managers';
import { index as propertiesIndex } from '@/routes/properties';
import { homes as myHomes } from '@/routes/tenant';
import { index as tenantsIndex } from '@/routes/tenants';
import type { NavItem } from '@/types';

export function AppSidebar() {
    const { auth, landlord } = usePage().props;
    const role = auth.activeRole;
    const isOwner = role === 'landlord';
    const permissions = landlord?.permissions ?? [];

    const mainNavItems: NavItem[] = [];

    if (role === 'tenant') {
        mainNavItems.push({ title: 'My homes', href: myHomes(), icon: House });
    } else {
        mainNavItems.push({
            title: 'Dashboard',
            href: dashboard(),
            icon: LayoutGrid,
        });
    }

    if (role === 'landlord' || role === 'manager') {
        mainNavItems.push({
            title: 'Properties',
            href: propertiesIndex(),
            icon: Building2,
        });

        if (isOwner || permissions.includes('tenants.view')) {
            mainNavItems.push({
                title: 'Tenants',
                href: tenantsIndex(),
                icon: Users,
            });
        }

        if (isOwner) {
            mainNavItems.push({
                title: 'Managers',
                href: managersIndex(),
                icon: UserCog,
            });
        }
    }

    return (
        <Sidebar collapsible="icon" variant="inset">
            <SidebarHeader>
                <SidebarMenu>
                    <SidebarMenuItem>
                        <SidebarMenuButton size="lg" asChild>
                            <Link href={dashboard()} prefetch>
                                <AppLogo />
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
                {role === 'manager' && landlord && (
                    <LandlordSwitcher landlord={landlord} />
                )}
            </SidebarHeader>

            <SidebarContent>
                <NavMain items={mainNavItems} />
            </SidebarContent>

            <SidebarFooter>
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}
```

Replace `resources/js/components/user-menu-content.tsx` with:

```tsx
import { Link, router, usePage } from '@inertiajs/react';
import { LogOut, Repeat, Settings } from 'lucide-react';
import {
    DropdownMenuGroup,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
} from '@/components/ui/dropdown-menu';
import { UserInfo } from '@/components/user-info';
import { useMobileNavigation } from '@/hooks/use-mobile-navigation';
import { logout } from '@/routes';
import { update as updateActiveRole } from '@/routes/active-role';
import { edit } from '@/routes/profile';
import type { User } from '@/types';

type Props = {
    user: User;
};

const roleLabels: Record<string, string> = {
    landlord: 'Landlord',
    manager: 'Manager',
    tenant: 'Tenant',
};

export function UserMenuContent({ user }: Props) {
    const cleanup = useMobileNavigation();
    const { auth } = usePage().props;
    const otherRoles = auth.roles.filter(
        (role) => role !== auth.activeRole && role in roleLabels,
    );

    const handleLogout = () => {
        cleanup();
        router.flushAll();
    };

    return (
        <>
            <DropdownMenuLabel className="p-0 font-normal">
                <div className="flex items-center gap-2 px-1 py-1.5 text-left text-sm">
                    <UserInfo user={user} showEmail={true} />
                </div>
            </DropdownMenuLabel>
            <DropdownMenuSeparator />
            <DropdownMenuGroup>
                <DropdownMenuItem asChild>
                    <Link
                        className="block w-full cursor-pointer"
                        href={edit()}
                        prefetch
                        onClick={cleanup}
                    >
                        <Settings className="mr-2" />
                        Settings
                    </Link>
                </DropdownMenuItem>
            </DropdownMenuGroup>
            {otherRoles.length > 0 && (
                <>
                    <DropdownMenuSeparator />
                    <DropdownMenuGroup>
                        <DropdownMenuLabel className="text-xs text-muted-foreground">
                            Switch role
                        </DropdownMenuLabel>
                        {otherRoles.map((role) => (
                            <DropdownMenuItem key={role} asChild>
                                <Link
                                    className="flex w-full cursor-pointer items-center"
                                    href={updateActiveRole()}
                                    method="put"
                                    data={{ role }}
                                    as="button"
                                    onClick={cleanup}
                                    data-test={`switch-role-${role}`}
                                >
                                    <Repeat className="mr-2" />
                                    {roleLabels[role]}
                                </Link>
                            </DropdownMenuItem>
                        ))}
                    </DropdownMenuGroup>
                </>
            )}
            <DropdownMenuSeparator />
            <DropdownMenuItem asChild>
                <Link
                    className="block w-full cursor-pointer"
                    href={logout()}
                    as="button"
                    onClick={handleLogout}
                    data-test="logout-button"
                >
                    <LogOut className="mr-2" />
                    Log out
                </Link>
            </DropdownMenuItem>
        </>
    );
}
```

- [ ] **Step 4: Full verification**

Run:

```bash
php artisan test
npm run check:fix && npm run build && npm run types:check
composer lint && composer test
```

Expected: all PASS, no oxlint/oxfmt/tsc errors, Larastan level 7 clean.

- [ ] **Step 5: Commit**

```bash
git add -A
git commit -m "feat(ui): landlord switcher, role switcher and permission-gated sidebar; extend route inventory"
```

---

## Phase 2b Done When

- `composer ci:check` passes locally and in CI.
- Manual smoke (`composer dev`, log in as `+2348000000001` / `password`):
  1. Add two properties. Managers > Invite manager: a fresh phone, "Selected properties" with one property, permissions "View tenants" + "Edit properties and units". Copy the `/invites/...` link from `storage/logs/laravel.log` (log SMS driver).
  2. In a private window open the link, create the account, enter the OTP from the log, accept. The manager sees only the selected property, can rename it and add a unit, cannot create or delete properties, sees no Managers item.
  3. As the owner, edit the manager to "All properties" and remove "Edit properties and units": the manager's next page load reflects it. Revoke: the manager's next request lands on "Who are you working for?".
  4. Add an offline tenant with a lease, click "Invite to Ibudo", accept from a fresh phone: the tenant lands on "My homes" with the lease; the owner's tenant page shows "On Ibudo".
  5. A user holding several roles can switch role from the user menu.

## Known accepted risks

Accepted for the MVP; also recorded in `docs/superpowers/plans/phase-2a-deferred.md` (Phase 7 (Admin) / accepted risks).

- **M4: manager self-link through a phone change.** A manager with `tenants.edit` on a visible offline tenant can change that tenant's phone to their own, send the invite and accept it, linking their own account to the tenant record (read-only "My homes" view of that lease). Every step is audited (`tenant.updated`, `tenant.invited`, `tenant.linked`, all with actor and landlord). Follow-up: owner approval for phone changes on tenants with invites, or an admin alert on `tenant.linked` where the linked user is a manager of that landlord.
- **M5: unique-phone oracle for selected-scope managers.** `TenantRequest` enforces phone uniqueness across the whole landlord, so a selected-scope manager with `tenants.create` learns that a phone already belongs to a tenant they cannot see. Exposes existence only, never the record. Follow-up: generic error text or owner-side merge flow.
- **M8: manager-issued tenant invite survives manager revocation.** An open tenant invite sent by a manager stays valid after that manager is revoked; accepting it links the tenant (who only sees their own tenancy). The owner can cancel it from the tenant page. Follow-up: revoke a manager's open tenant invites when the assignment is revoked.

## Self-Review

**Spec coverage (scope items 1-12):**
1. Invites (generic table, hashed 48-char token, 7-day expiry, single use, SMS link, resend rotates, revoke): Task 6 (`InviteService`, `Invite`); resend/revoke for managers Task 8, UI Task 9; tenants Task 10. Tenant invites are superseded per target and die when the tenant phone changes (Tasks 6, 10).
2. Acceptance (who/what page, verified phone match, invite registration with no role until acceptance, login-then-accept, idempotent + transactional, non-invitable roles refused, clear errors, mismatch without details): Task 6 (`AcceptInvite`), Task 7 (controllers, pages, tests incl. public registration still landlord).
3. Managers (`manager_assignments` + pivot, partial unique active index, multi-landlord, owner list/invite/edit/revoke/resend): Task 2 (schema/model), Task 8 (backend, handler incl. duplicate-insert guard, policy), Task 9 (pages).
4. Manager powers (`properties.manage` off by default, all vs selected rules, owner-only deletes, no lazy-create): Task 2 (`AccessScope::canCreateProperties/canManageProperty`), Task 4 (policies, tests), Task 3 (no lazy-create test).
5. Tenant visibility (all vs selected incl. past/upcoming leases + own lease-less tenants, `created_by_user_id`, permission-gated writes, `tenants.view` required for lease creation, occupant names and as a prerequisite permission, selected-scope lease units): Task 2 (`Tenant::visibleTo`, migration), Task 4 (occupant names), Task 5 (policies/controllers/tests), Task 8 (permission rule).
6. Access layer (assignment cached per request, property dimension in `allows()`, central `visibleTo` scopes on every list, LeaseController lists/lookups, TenantController::show leases, LandlordOverview, `PropertyPolicy::viewAny`): Tasks 2, 3, 4, 5.
7. Landlord context (`landlord,manager`, session choice re-validated, auto-select single, chooser for several, revocation next request, shared resolver for middleware + dashboard, shared prop only on context routes): Task 3.
8. Frontend (switcher with `accessible`, `can` props, gated sidebar, manager pages, invite pages, role switcher): Tasks 3, 4, 5, 7, 9, 10, 11.
9. Tenant linking (invite from tenant page by owner or `tenants.edit` manager, `tenants.user_id`, tenant of many landlords, My homes outside `landlord.context` scoped by `user_id`): Task 10.
10. Audit (manager writes via `ManagerAudit`; owner manager-management and all tenant invite actions via `AuditLogger`; tests assert actor/landlord/before/after): Tasks 4, 5, 8, 10.
11. Module cycle (`UnitOccupancy` contract, `Unit` lease relations removed, boundary test also guards Identity): Task 1.
12. 2a deferred: `can_manage` (Task 5), status label casing (Task 1), case-insensitive unit labels (Task 1), shared prop null test (Tasks 1, 3), sibling phone collision + email validation tests (Task 1), route inventory extended (Tasks 3, 10, 11; green after every task).

**Placeholder scan:** no TBD/TODO/"similar to"; every code step shows full files or exact old/new snippets; every run step has a command and expected result.

**Name/type consistency (re-checked after review fixes):** `LandlordContext::SESSION_KEY` (Tasks 3, 8); `LandlordAccess::forUser()/forUserOrFail()/flush()` (Tasks 2-5, 8); `AccessScope::grants()/includes()/canManageProperty()` (Tasks 2, 4, 5); `ManagerAudit::record(User, string, Model, array, array)` (Tasks 4, 5, 10 for `TenantController` only); `AuditLogger::record(string, ?Model, array, array, ?int)` (Tasks 8, 10 incl. `TenantInviteController`); `UnitOccupancy::occupants()/hasLeaseHistory()` (Tasks 1, 4, 5); `InviteService::create(User, int, Role, string, ?string, ?string, ?int, array)` / `revoke(Invite)` (Tasks 6, 8, 10); `InviteHandlers::register(Role, class-string)` (Tasks 6, 8, 10, tests); `InviteUnavailableException::forStatus(InviteStatus::Pending)` message `This invite cannot be accepted.` (Task 6 code and test); `Invite::TARGET_TENANT` (Task 10); `LeasePolicy::create` = `tenants.view` + `leases.manage`, mirrored by `can.create_lease` in `PropertyController` (scope grants) and `TenantController` (`Gate::allows('create', Lease::class)`), and every test that creates leases as a manager grants both (Tasks 5, 8); `RouteInventoryTest::OUTSIDE_LANDLORD_CONTEXT` created in Task 3, extended in Task 10, second test added in Task 11; route names `landlord-context.edit/update`, `managers.*`, `manager-invites.*`, `tenants.invite.store/destroy`, `invites.show/accept/register/register.store`, `tenant.homes` match PHP routes, tests and Wayfinder imports; Task 8 tests avoid `component()` (pages land in Task 9, `ensure_pages_exist` is on) and Task 9's `ManagerPagesTest` asserts them; Inertia prop names (`can.*`, `can_manage`, `status_label`, `tenant_name`, `landlord.role/permissions/accessible`, `overview.can_view_tenants`, `invite`) match TS types and pages. Fixed inline earlier: `UnitOccupancy` docblock no longer names the Tenancy namespace; jsonb payload/audit comparisons use `assertEquals`.

**Assumptions recorded for review:**
- `invites.payload` (jsonb) and `invites.accepted_user_id` are added beyond the spec's column list: manager scope/permissions travel with the invite until acceptance; `accepted_user_id` makes acceptance idempotent.
- Invite registration creates the account with no role; `AcceptInvite` grants the invited role and the accept action makes it active.
- Only five permissions are offered to managers today (`LandlordPermission::assignable()`); charges/payments/reports keys stay in the enum for later phases.
- A manager without `tenants.view` sees no tenant figures on the dashboard and no occupant names on property pages.
- A revoked manager is redirected to the chooser (not 403) on the next request.
- One tenant record per user per landlord (partial unique index).
