# Phase 2a: Portfolio + Tenancy Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A landlord can manage properties, units, tenants (including offline tenants with no app account) and leases in the Ibudo web app, with strict per-landlord data isolation.

**Architecture:** Two new modules: `app/Modules/Portfolio` (landlords, properties, units, landlord context + access) and `app/Modules/Tenancy` (tenants, leases). Every customer row carries `landlord_id`. A request-scoped `CurrentLandlord` is resolved by middleware; policies delegate to `LandlordAccess`, which in 2a allows only the owner and in Phase 2b also checks manager assignments. UI is Inertia React pages using the kit's shadcn components.

**Tech Stack:** Laravel 13, PHP 8.4, Postgres 17, Inertia 3 + React 19 + TypeScript, Wayfinder, spatie/laravel-permission, PHPUnit 12.

Spec: `docs/superpowers/specs/2026-12-07-mvp-core-collections-design.md` (sections 4 Portfolio/Tenancy/access, 5.1 steps 1-2, 8 Landlord app). Deferred items: `docs/superpowers/plans/phase-1-deferred.md`.

Phase 2 is split: **2a** (this plan) = landlord-only portfolio + tenancy. **2b** (next plan) = invites, managers with scoped permissions, tenant account linking.

## Global Constraints

- Every landlord-owned table has a `landlord_id` column (including `units` and `leases`, denormalized for scoping). Every controller query for customer data is filtered by the current landlord. Cross-landlord access returns 403 (policy) or 404 (scoped lookup), never data.
- FormRequests authorize via the policy in `authorize()` (before validation), so validation errors never reveal another landlord's data; controllers also call `Gate::authorize`.
- Policies delegate to `App\Modules\Portfolio\Access\LandlordAccess`. In 2a only the landlord owner is allowed. Properties and units: owner-only (`isOwner`). Tenants and leases: `allows(..., LandlordPermission::...)`.
- Money: integer minor units (kobo) plus ISO currency. Amounts typed by users are decimal strings (`"1,200,000.50"`) parsed with `Money::fromDecimal()`. Lease currency = landlord currency.
- Phone numbers: E.164, parsed with `PhoneNumber::normalize()` (default `NG`).
- Business dates ("today") come from `App\Support\BusinessDate::today()` in `config('ibudo.timezone')` = `Africa/Lagos`.
- Users can no longer delete their own account. Records with dependents cannot be deleted (property with units, unit with leases, tenant with leases).
- Routes for this phase sit behind `['web', 'auth', 'phone.verified', 'active.role:landlord', 'landlord.context']`.
- Frontend: use named-route imports from Wayfinder (`@/routes/...`), kit components (`@/components/ui/*`, `Heading`, `InputError`), native `<select>` and `<input type="date">`. No new npm dependencies.
- Tests: PHPUnit 12 on Postgres. Before each commit: `composer test`; when TS changed also `npm run check:fix && npm run build && npm run types:check`.

---

## File Structure

```
app/Support/Money.php                         (modify) fromDecimal, toDecimalString, JsonSerializable
app/Support/Casts/MoneyCast.php               Eloquent cast: two columns <-> Money
app/Support/BusinessDate.php                  today() in business timezone
config/ibudo.php                              timezone
app/Modules/Identity/Http/Middleware/EnsureActiveRole.php
app/Modules/Identity/Otp/OtpThrottledException.php        (modify) humanRetryAfter()
app/Modules/Identity/Support/PhoneNumber.php              (modify) mask()
app/Modules/Portfolio/
  PortfolioServiceProvider.php
  routes.php
  Access/CurrentLandlord.php                  request-scoped current landlord
  Access/LandlordAccess.php                   owner (2a) / manager (2b) checks
  Access/LandlordResolver.php                 owner -> landlord (lazy create)
  Enums/LandlordPermission.php
  Enums/PropertyType.php
  Http/Middleware/ResolveCurrentLandlord.php
  Http/Controllers/PropertyController.php
  Http/Controllers/UnitController.php
  Http/Requests/PropertyRequest.php
  Http/Requests/UnitRequest.php
  Models/{Landlord,Property,Unit}.php
  Policies/{PropertyPolicy,UnitPolicy}.php
app/Modules/Tenancy/
  TenancyServiceProvider.php
  routes.php
  Actions/{CreateLease,EndLease}.php
  Console/SyncLeaseStatuses.php
  Enums/{LeasePeriod,LeaseStatus}.php
  Exceptions/LeaseOverlapException.php
  Http/Controllers/{TenantController,LeaseController}.php
  Http/Requests/{TenantRequest,LeaseRequest}.php
  Models/{Tenant,Lease}.php
  Policies/{TenantPolicy,LeasePolicy}.php
  Queries/LandlordOverview.php
app/Http/Controllers/DashboardController.php
database/factories/{LandlordFactory,PropertyFactory,UnitFactory,TenantFactory,LeaseFactory}.php
database/migrations/2026_12_08_0000{01..05}_*.php
resources/js/lib/money.ts
resources/js/types/portfolio.ts
resources/js/pages/properties/{index,create,edit,show}.tsx
resources/js/pages/units/edit.tsx
resources/js/pages/tenants/{index,create,edit,show}.tsx
resources/js/pages/leases/create.tsx
resources/js/pages/landlord/dashboard.tsx
tests/Concerns/CreatesLandlords.php
tests/Unit/Support/{MoneyTest,MoneyCastTest}.php, tests/Unit/Identity/{PhoneNumberTest,OtpThrottledExceptionTest}.php
tests/Feature/Portfolio/{LandlordContextTest,PropertyTest,UnitTest}.php
tests/Feature/Tenancy/{TenantTest,LeaseTest,SyncLeaseStatusesTest}.php
tests/Feature/{DatabaseSeederTest,LandlordDashboardTest}.php
```

---

### Task 1: Housekeeping and disable self-delete

**Files:**
- Modify: `routes/settings.php`, `app/Http/Controllers/Settings/ProfileController.php`, `resources/js/pages/settings/profile.tsx`, `tests/Feature/Settings/ProfileUpdateTest.php`, `tests/TestCase.php`, `database/seeders/DatabaseSeeder.php`, `docs/superpowers/plans/2026-12-07-00-roadmap.md`, `.gitignore` (only if needed)
- Delete: `app/Http/Requests/Settings/ProfileDeleteRequest.php`, `resources/js/components/delete-user.tsx`
- Create: `.env.testing` (gitignored, not committed), `tests/Feature/DatabaseSeederTest.php`

**Interfaces:**
- Produces: no `profile.destroy` route. Roles come from the `seed_roles` migration only (TestCase no longer seeds). `DatabaseSeeder` is idempotent and creates landlord login `+2348000000001` / `password`.

- [ ] **Step 1: Write failing tests**

Append to `tests/Feature/Settings/ProfileUpdateTest.php` (inside the class):

```php
    public function test_users_cannot_delete_their_own_account(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->delete('/settings/profile')->assertMethodNotAllowed();

        $this->assertModelExists($user);
    }
```

`tests/Feature/DatabaseSeederTest.php`:

```php
<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Identity\Enums\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DatabaseSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeder_is_idempotent_and_creates_verified_landlord(): void
    {
        $this->seed();
        $this->seed();

        $users = User::where('phone', '+2348000000001')->get();
        $this->assertCount(1, $users);
        $this->assertTrue($users[0]->hasVerifiedPhone());
        $this->assertSame(Role::Landlord, $users[0]->activeRole());
    }

    public function test_roles_exist_from_migrations_without_seeding(): void
    {
        $this->assertSame(
            collect(Role::cases())->map->value->sort()->values()->all(),
            \Spatie\Permission\Models\Role::pluck('name')->sort()->values()->all(),
        );
    }
}
```

Run: `php artisan test tests/Feature/Settings/ProfileUpdateTest.php tests/Feature/DatabaseSeederTest.php`
Expected: FAIL (delete returns redirect, seeder second run violates unique phone).

- [ ] **Step 2: Remove self-delete**

In `routes/settings.php` delete the line:

```php
    Route::delete('settings/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
```

In `app/Http/Controllers/Settings/ProfileController.php` delete the whole `destroy()` method and the now-unused imports `use App\Http\Requests\Settings\ProfileDeleteRequest;` and `use Illuminate\Support\Facades\Auth;`.

In `resources/js/pages/settings/profile.tsx` delete the line `import DeleteUser from '@/components/delete-user';` and the element `<DeleteUser />`.

```bash
rm app/Http/Requests/Settings/ProfileDeleteRequest.php resources/js/components/delete-user.tsx
grep -n "profile.destroy\|ProfileDeleteRequest\|delete-user" -r app routes resources tests
```

In `tests/Feature/Settings/ProfileUpdateTest.php`, delete every existing test method that calls `route('profile.destroy')` (the grep above lists them). Keep the new test from Step 1.

- [ ] **Step 3: Roles via migration only; idempotent seeder**

In `tests/TestCase.php` delete the two properties `protected $seed = true;` and `protected $seeder = RolesSeeder::class;` and the import `use Database\Seeders\RolesSeeder;`.

Replace `database/seeders/DatabaseSeeder.php` with:

```php
<?php

namespace Database\Seeders;

use App\Models\User;
use App\Modules\Identity\Enums\Role;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(RolesSeeder::class);

        $user = User::firstOrCreate(
            ['phone' => '+2348000000001'],
            ['name' => 'Test Landlord', 'email' => 'test@example.com', 'password' => 'password'],
        );

        if (! $user->hasVerifiedPhone()) {
            $user->markPhoneAsVerified();
        }

        if (! $user->hasRole(Role::Landlord->value)) {
            $user->assignRole(Role::Landlord->value);
        }

        $user->switchRole(Role::Landlord);
    }
}
```

- [ ] **Step 4: `.env.testing` so `--env=testing` never touches the dev DB**

```bash
grep -qx ".env.testing" .gitignore || echo ".env.testing" >> .gitignore
cp .env .env.testing
sed -i '' 's/^DB_DATABASE=landlord$/DB_DATABASE=landlord_testing/' .env.testing
sed -i '' 's/^APP_ENV=.*/APP_ENV=testing/' .env.testing
php artisan db:show --env=testing | grep -i "landlord_testing"
```

Expected: the `db:show` output names `landlord_testing`. `.env.testing` must not be committed (`git status` must not list it).

- [ ] **Step 5: Roadmap**

In `docs/superpowers/plans/2026-12-07-00-roadmap.md`, in the Phase 2 row, replace `; Redis in docker-compose` with nothing, and append to the Phase 2 "Delivers" cell: ` Split into 2a (portfolio + tenancy, landlord only) and 2b (invites, managers, tenant account linking).` In the Phase 6 row "Delivers" cell append `, Redis + Horizon`.

- [ ] **Step 6: Run checks and commit**

```bash
php artisan test
npm run check:fix && npm run build && npm run types:check
composer test
git add -A
git status --short   # .env.testing must NOT appear
git commit -m "chore: disable self-delete, roles via migration, idempotent seeder, testing env"
```

---

### Task 2: Money parsing, Money cast, business date

**Files:**
- Modify: `app/Support/Money.php`, `tests/Unit/Support/MoneyTest.php`
- Create: `app/Support/Casts/MoneyCast.php`, `app/Support/BusinessDate.php`, `config/ibudo.php`, `tests/Unit/Support/MoneyCastTest.php`, `tests/Feature/BusinessDateTest.php`

**Interfaces:**
- Produces:
  - `Money::fromDecimal(string $value, string $currency): Money` (accepts `"1200000"`, `"1,200,000.5"`, `" 99.05 "`; throws `InvalidArgumentException` otherwise)
  - `Money::toDecimalString(): string` (`"1200000.50"`)
  - `Money implements JsonSerializable` → `['amount' => int, 'currency' => string]`
  - `App\Support\Casts\MoneyCast` used as `'rent' => MoneyCast::class.':rent_amount,currency'`
  - `App\Support\BusinessDate::today(): CarbonImmutable` (start of day in `config('ibudo.timezone')`)

- [ ] **Step 1: Failing tests**

Append to `tests/Unit/Support/MoneyTest.php` (inside the class):

```php
    public function test_from_decimal_parses_naira_strings(): void
    {
        $this->assertSame(120000000, Money::fromDecimal('1200000', 'NGN')->amount);
        $this->assertSame(120000050, Money::fromDecimal('1,200,000.5', 'NGN')->amount);
        $this->assertSame(9905, Money::fromDecimal(' 99.05 ', 'NGN')->amount);
        $this->assertSame('NGN', Money::fromDecimal('1', 'NGN')->currency);
    }

    public function test_from_decimal_rejects_bad_input(): void
    {
        foreach (['', 'abc', '1.234', '-5', '1e5', '12.'] as $bad) {
            try {
                Money::fromDecimal($bad, 'NGN');
                $this->fail("Accepted [{$bad}]");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_to_decimal_string(): void
    {
        $this->assertSame('1200000.50', Money::of(120000050, 'NGN')->toDecimalString());
        $this->assertSame('0.05', Money::of(5, 'NGN')->toDecimalString());
        $this->assertSame('-1.00', Money::of(-100, 'NGN')->toDecimalString());
    }

    public function test_json_serializes_to_amount_and_currency(): void
    {
        $this->assertSame('{"amount":150,"currency":"NGN"}', json_encode(Money::of(150, 'NGN')));
    }
```

`tests/Unit/Support/MoneyCastTest.php`:

```php
<?php

namespace Tests\Unit\Support;

use App\Support\Casts\MoneyCast;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class MoneyCastTest extends TestCase
{
    private function model(): Model
    {
        return new class extends Model {};
    }

    public function test_get_builds_money_from_two_columns(): void
    {
        $cast = new MoneyCast('rent_amount', 'currency');

        $money = $cast->get($this->model(), 'rent', null, ['rent_amount' => '150000', 'currency' => 'NGN']);

        $this->assertNotNull($money);
        $this->assertTrue($money->equals(Money::of(150000, 'NGN')));
    }

    public function test_get_returns_null_when_columns_missing(): void
    {
        $cast = new MoneyCast('rent_amount', 'currency');

        $this->assertNull($cast->get($this->model(), 'rent', null, []));
    }

    public function test_set_splits_money_into_columns(): void
    {
        $cast = new MoneyCast('rent_amount', 'currency');

        $this->assertSame(
            ['rent_amount' => 500, 'currency' => 'NGN'],
            $cast->set($this->model(), 'rent', Money::of(500, 'NGN'), []),
        );
    }

    public function test_set_rejects_non_money(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new MoneyCast('rent_amount', 'currency'))->set($this->model(), 'rent', 500, []);
    }
}
```

`tests/Feature/BusinessDateTest.php`:

```php
<?php

namespace Tests\Feature;

use App\Support\BusinessDate;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class BusinessDateTest extends TestCase
{
    public function test_today_uses_lagos_timezone(): void
    {
        // 23:30 UTC on Jan 14 is 00:30 on Jan 15 in Lagos (UTC+1).
        $this->travelTo(Carbon::parse('2027-01-14 23:30:00', 'UTC'));

        $this->assertSame('2027-01-15', BusinessDate::today()->toDateString());
        $this->assertSame('00:00:00', BusinessDate::today()->format('H:i:s'));
    }
}
```

Run: `php artisan test tests/Unit/Support tests/Feature/BusinessDateTest.php`
Expected: FAIL (methods/classes missing).

- [ ] **Step 2: Implement**

In `app/Support/Money.php`: change the class declaration to `final readonly class Money implements JsonSerializable` (add `use JsonSerializable;`) and add these methods:

```php
    /**
     * Parse a user-typed decimal amount for a two-decimal currency (e.g. "1,200,000.50").
     */
    public static function fromDecimal(string $value, string $currency): self
    {
        $normalized = str_replace([',', ' '], '', trim($value));

        if (preg_match('/^(\d{1,15})(?:\.(\d{1,2}))?\z/', $normalized, $matches) !== 1) {
            throw new InvalidArgumentException("Invalid amount [{$value}].");
        }

        $minor = ((int) $matches[1]) * 100 + (int) str_pad($matches[2] ?? '', 2, '0');

        return self::of($minor, $currency);
    }

    public function toDecimalString(): string
    {
        $absolute = abs($this->amount);

        return ($this->amount < 0 ? '-' : '')
            .intdiv($absolute, 100)
            .'.'
            .str_pad((string) ($absolute % 100), 2, '0', STR_PAD_LEFT);
    }

    /**
     * @return array{amount: int, currency: string}
     */
    public function jsonSerialize(): array
    {
        return ['amount' => $this->amount, 'currency' => $this->currency];
    }
```

`app/Support/Casts/MoneyCast.php`:

```php
<?php

namespace App\Support\Casts;

use App\Support\Money;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * @implements CastsAttributes<Money, Money>
 */
final class MoneyCast implements CastsAttributes
{
    public function __construct(
        private readonly string $amountColumn,
        private readonly string $currencyColumn,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?Money
    {
        $amount = $attributes[$this->amountColumn] ?? null;
        $currency = $attributes[$this->currencyColumn] ?? null;

        if (! is_numeric($amount) || ! is_string($currency)) {
            return null;
        }

        return Money::of((int) $amount, $currency);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, int|string>
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): array
    {
        if (! $value instanceof Money) {
            throw new InvalidArgumentException("[{$key}] must be a Money instance.");
        }

        return [$this->amountColumn => $value->amount, $this->currencyColumn => $value->currency];
    }
}
```

`config/ibudo.php`:

```php
<?php

return [
    'timezone' => env('BUSINESS_TIMEZONE', 'Africa/Lagos'),
];
```

`app/Support/BusinessDate.php`:

```php
<?php

namespace App\Support;

use Carbon\CarbonImmutable;

final class BusinessDate
{
    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now((string) config('ibudo.timezone'))->startOfDay();
    }
}
```

- [ ] **Step 3: Run tests and commit**

```bash
php artisan test tests/Unit/Support tests/Feature/BusinessDateTest.php
composer test
git add app/Support config/ibudo.php tests/Unit/Support tests/Feature/BusinessDateTest.php
git commit -m "feat: money parsing and cast, business date"
```

---

### Task 3: Landlord context and access

**Files:**
- Create: `database/migrations/2026_12_08_000001_create_landlords_table.php`, `app/Modules/Portfolio/Models/Landlord.php`, `database/factories/LandlordFactory.php`, `app/Modules/Portfolio/Enums/LandlordPermission.php`, `app/Modules/Portfolio/Access/{CurrentLandlord,LandlordAccess,LandlordResolver}.php`, `app/Modules/Portfolio/Http/Middleware/ResolveCurrentLandlord.php`, `app/Modules/Identity/Http/Middleware/EnsureActiveRole.php`, `app/Modules/Portfolio/PortfolioServiceProvider.php`, `app/Modules/Portfolio/routes.php`, `tests/Concerns/CreatesLandlords.php`, `tests/Feature/Portfolio/LandlordContextTest.php`
- Modify: `app/Models/User.php`, `bootstrap/app.php`, `bootstrap/providers.php`, `app/Http/Middleware/HandleInertiaRequests.php`, `resources/js/types/auth.ts`

**Interfaces:**
- Consumes: `Role` enum, `User::activeRole()`, `User::switchRole()`.
- Produces:
  - `Landlord` model (`id`, `owner_user_id`, `display_name`, `country`, `currency`, `kyc_status`, `payouts_enabled`, `fee_plan_id`, `invoice_lead_days`), `Landlord::owner(): BelongsTo`, `User::landlord(): HasOne`
  - `LandlordPermission` enum: `TenantsView='tenants.view'`, `TenantsCreate='tenants.create'`, `TenantsEdit='tenants.edit'`, `LeasesManage='leases.manage'`, `ChargesManage='charges.manage'`, `PaymentsView='payments.view'`, `PaymentsRecordOffline='payments.record_offline'`, `ReportsView='reports.view'`
  - `CurrentLandlord` (scoped): `set(Landlord)`, `get(): Landlord` (throws `LogicException` if unset), `id(): ?int`, `isResolved(): bool`
  - `LandlordAccess` (scoped): `isOwner(User $user, int $landlordId): bool`, `allows(User $user, int $landlordId, LandlordPermission $permission): bool`
  - `LandlordResolver::forOwner(User $user): Landlord` (creates on first use)
  - Middleware aliases `active.role:<role>[,<role>]` and `landlord.context`
  - Inertia shared prop `landlord: {id, display_name} | null`
  - Test trait `Tests\Concerns\CreatesLandlords::createLandlord(): Landlord` (owner has verified phone, landlord role, active role landlord)

- [ ] **Step 1: Failing test**

`tests/Concerns/CreatesLandlords.php`:

```php
<?php

namespace Tests\Concerns;

use App\Modules\Portfolio\Models\Landlord;

trait CreatesLandlords
{
    protected function createLandlord(): Landlord
    {
        return Landlord::factory()->create();
    }
}
```

`tests/Feature/Portfolio/LandlordContextTest.php`:

```php
<?php

namespace Tests\Feature\Portfolio;

use App\Models\User;
use App\Modules\Admin\Audit\AuditLogger;
use App\Modules\Identity\Enums\Role;
use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Models\Landlord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\CreatesLandlords;
use Tests\TestCase;

class LandlordContextTest extends TestCase
{
    use CreatesLandlords, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware(['web', 'auth', 'phone.verified', 'active.role:landlord', 'landlord.context'])
            ->get('/_test/landlord', fn () => response()->json(['id' => app(CurrentLandlord::class)->id()]));
    }

    private function landlordUser(): User
    {
        $user = User::factory()->create(['name' => 'Ada Obi']);
        $user->assignRole(Role::Landlord->value);
        $user->switchRole(Role::Landlord);

        return $user;
    }

    public function test_landlord_profile_is_created_lazily_once(): void
    {
        $user = $this->landlordUser();

        $first = $this->actingAs($user)->getJson('/_test/landlord')->assertOk()->json('id');
        $second = $this->actingAs($user)->getJson('/_test/landlord')->assertOk()->json('id');

        $this->assertSame($first, $second);
        $this->assertDatabaseCount('landlords', 1);
        $this->assertDatabaseHas('landlords', [
            'owner_user_id' => $user->id,
            'display_name' => 'Ada Obi',
            'country' => 'NG',
            'currency' => 'NGN',
            'payouts_enabled' => false,
            'invoice_lead_days' => 30,
        ]);
    }

    public function test_non_landlord_active_role_is_forbidden(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::Landlord->value, Role::Tenant->value);
        $user->switchRole(Role::Tenant);

        $this->actingAs($user)->getJson('/_test/landlord')->assertForbidden();

        $user->switchRole(Role::Landlord);
        $this->actingAs($user)->getJson('/_test/landlord')->assertOk();
    }

    public function test_user_without_roles_is_forbidden(): void
    {
        $this->actingAs(User::factory()->create())->getJson('/_test/landlord')->assertForbidden();
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/_test/landlord')->assertRedirect(route('login'));
    }

    public function test_access_allows_owner_only_for_current_landlord(): void
    {
        $mine = $this->createLandlord();
        $other = $this->createLandlord();

        app(CurrentLandlord::class)->set($mine);
        $access = app(LandlordAccess::class);

        $this->assertTrue($access->isOwner($mine->owner, $mine->id));
        $this->assertTrue($access->allows($mine->owner, $mine->id, LandlordPermission::TenantsView));
        $this->assertFalse($access->isOwner($mine->owner, $other->id));
        $this->assertFalse($access->allows($other->owner, $mine->id, LandlordPermission::TenantsView));
    }

    public function test_audit_log_landlord_id_references_landlords(): void
    {
        $landlord = $this->createLandlord();

        $log = app(AuditLogger::class)->record('landlord.test', landlordId: $landlord->id);

        $this->assertSame($landlord->id, $log->landlord_id);
        $this->assertInstanceOf(Landlord::class, $landlord->owner->landlord);
    }
}
```

Run: `php artisan test tests/Feature/Portfolio/LandlordContextTest.php`
Expected: FAIL (classes/middleware missing).

- [ ] **Step 2: Migration, model, factory, enum**

`database/migrations/2026_12_08_000001_create_landlords_table.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('landlords', function (Blueprint $table) {
            $table->id();
            $table->foreignId('owner_user_id')->unique()->constrained('users')->restrictOnDelete();
            $table->string('display_name');
            $table->char('country', 2)->default('NG');
            $table->char('currency', 3)->default('NGN');
            $table->string('kyc_status', 20)->default('unverified');
            $table->boolean('payouts_enabled')->default(false);
            $table->unsignedBigInteger('fee_plan_id')->nullable();
            $table->unsignedSmallInteger('invoice_lead_days')->default(30);
            $table->timestamps();
        });

        Schema::table('audit_logs', function (Blueprint $table) {
            $table->foreign('landlord_id')->references('id')->on('landlords')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropForeign(['landlord_id']);
        });

        Schema::dropIfExists('landlords');
    }
};
```

`app/Modules/Portfolio/Models/Landlord.php`:

```php
<?php

namespace App\Modules\Portfolio\Models;

use App\Models\User;
use Database\Factories\LandlordFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $owner_user_id
 * @property string $display_name
 * @property string $country
 * @property string $currency
 * @property string $kyc_status
 * @property bool $payouts_enabled
 * @property int|null $fee_plan_id
 * @property int $invoice_lead_days
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $owner
 */
class Landlord extends Model
{
    /** @use HasFactory<LandlordFactory> */
    use HasFactory;

    protected $fillable = ['owner_user_id', 'display_name', 'country', 'currency', 'invoice_lead_days'];

    protected function casts(): array
    {
        return [
            'payouts_enabled' => 'boolean',
            'invoice_lead_days' => 'integer',
        ];
    }

    protected static function newFactory(): LandlordFactory
    {
        return LandlordFactory::new();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }
}
```

`database/factories/LandlordFactory.php`:

```php
<?php

namespace Database\Factories;

use App\Models\User;
use App\Modules\Identity\Enums\Role;
use App\Modules\Portfolio\Models\Landlord;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Landlord>
 */
class LandlordFactory extends Factory
{
    protected $model = Landlord::class;

    public function definition(): array
    {
        return [
            'owner_user_id' => User::factory(),
            'display_name' => fake()->name(),
            'country' => 'NG',
            'currency' => 'NGN',
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (Landlord $landlord) {
            $owner = $landlord->owner;

            if (! $owner->hasRole(Role::Landlord->value)) {
                $owner->assignRole(Role::Landlord->value);
            }

            $owner->switchRole(Role::Landlord);
        });
    }
}
```

In `app/Models/User.php` add (with imports `use App\Modules\Portfolio\Models\Landlord;` and `use Illuminate\Database\Eloquent\Relations\HasOne;`):

```php
    /**
     * @return HasOne<Landlord, $this>
     */
    public function landlord(): HasOne
    {
        return $this->hasOne(Landlord::class, 'owner_user_id');
    }
```

`app/Modules/Portfolio/Enums/LandlordPermission.php`:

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
}
```

- [ ] **Step 3: Access services and middleware**

`app/Modules/Portfolio/Access/CurrentLandlord.php`:

```php
<?php

namespace App\Modules\Portfolio\Access;

use App\Modules\Portfolio\Models\Landlord;
use LogicException;

final class CurrentLandlord
{
    private ?Landlord $landlord = null;

    public function set(Landlord $landlord): void
    {
        $this->landlord = $landlord;
    }

    public function get(): Landlord
    {
        return $this->landlord ?? throw new LogicException('No current landlord has been resolved.');
    }

    public function id(): ?int
    {
        return $this->landlord?->id;
    }

    public function isResolved(): bool
    {
        return $this->landlord !== null;
    }
}
```

`app/Modules/Portfolio/Access/LandlordAccess.php`:

```php
<?php

namespace App\Modules\Portfolio\Access;

use App\Models\User;
use App\Modules\Portfolio\Enums\LandlordPermission;

final class LandlordAccess
{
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
     * Phase 2a: owners hold every permission. Phase 2b adds manager assignments here.
     */
    public function allows(User $user, int $landlordId, LandlordPermission $permission): bool
    {
        return $this->isOwner($user, $landlordId);
    }
}
```

`app/Modules/Portfolio/Access/LandlordResolver.php`:

```php
<?php

namespace App\Modules\Portfolio\Access;

use App\Models\User;
use App\Modules\Portfolio\Models\Landlord;

final class LandlordResolver
{
    public function forOwner(User $user): Landlord
    {
        return Landlord::query()->firstOrCreate(
            ['owner_user_id' => $user->id],
            ['display_name' => $user->name],
        );
    }
}
```

`app/Modules/Identity/Http/Middleware/EnsureActiveRole.php`:

```php
<?php

namespace App\Modules\Identity\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();
        $active = $user instanceof User ? $user->activeRole()?->value : null;

        abort_unless($active !== null && in_array($active, $roles, true), 403);

        return $next($request);
    }
}
```

`app/Modules/Portfolio/Http/Middleware/ResolveCurrentLandlord.php`:

```php
<?php

namespace App\Modules\Portfolio\Http\Middleware;

use App\Models\User;
use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Access\LandlordResolver;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveCurrentLandlord
{
    public function __construct(
        private readonly CurrentLandlord $current,
        private readonly LandlordResolver $resolver,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        abort_unless($user instanceof User, 403);

        $this->current->set($this->resolver->forOwner($user));

        return $next($request);
    }
}
```

In `bootstrap/app.php`, extend the existing `$middleware->alias([...])` call so it reads (add the two imports at the top):

```php
        $middleware->alias([
            'phone.verified' => EnsurePhoneIsVerified::class,
            'active.role' => EnsureActiveRole::class,
            'landlord.context' => ResolveCurrentLandlord::class,
        ]);
```

with `use App\Modules\Identity\Http\Middleware\EnsureActiveRole;` and `use App\Modules\Portfolio\Http\Middleware\ResolveCurrentLandlord;`.

- [ ] **Step 4: Provider, routes file, shared prop**

`app/Modules/Portfolio/routes.php`:

```php
<?php

use Illuminate\Support\Facades\Route;

// Landlord-context routes. The provider wraps this file in the landlord middleware stack.
```

`app/Modules/Portfolio/PortfolioServiceProvider.php`:

```php
<?php

namespace App\Modules\Portfolio;

use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Access\LandlordAccess;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class PortfolioServiceProvider extends ServiceProvider
{
    /** @var list<string> */
    public const LANDLORD_MIDDLEWARE = ['web', 'auth', 'phone.verified', 'active.role:landlord', 'landlord.context'];

    public function register(): void
    {
        $this->app->scoped(CurrentLandlord::class);
        $this->app->scoped(LandlordAccess::class);
    }

    public function boot(): void
    {
        Route::middleware(self::LANDLORD_MIDDLEWARE)->group(__DIR__.'/routes.php');
    }
}
```

Add `App\Modules\Portfolio\PortfolioServiceProvider::class` to `bootstrap/providers.php` (with its `use` import), after `IdentityServiceProvider`.

In `app/Http/Middleware/HandleInertiaRequests.php` `share()`, add after the `'auth'` entry (import `use App\Modules\Portfolio\Access\CurrentLandlord;`):

```php
            'landlord' => function () {
                $current = app(CurrentLandlord::class);

                return $current->isResolved()
                    ? ['id' => $current->get()->id, 'display_name' => $current->get()->display_name]
                    : null;
            },
```

In `resources/js/types/auth.ts` add:

```ts
export type LandlordContext = {
    id: number;
    display_name: string;
};
```

- [ ] **Step 5: Run tests and commit**

```bash
php artisan migrate
php artisan test tests/Feature/Portfolio/LandlordContextTest.php
npm run check:fix && npm run build && npm run types:check
composer test
git add -A
git commit -m "feat(portfolio): landlord profile, current landlord context and access"
```

---

### Task 4: Properties and units

**Files:**
- Create: `database/migrations/2026_12_08_000002_create_properties_and_units_tables.php`, `app/Modules/Portfolio/Enums/PropertyType.php`, `app/Modules/Portfolio/Models/{Property,Unit}.php`, `database/factories/{PropertyFactory,UnitFactory}.php`, `app/Modules/Portfolio/Policies/{PropertyPolicy,UnitPolicy}.php`, `app/Modules/Portfolio/Http/Requests/{PropertyRequest,UnitRequest}.php`, `app/Modules/Portfolio/Http/Controllers/{PropertyController,UnitController}.php`, `resources/js/types/portfolio.ts`, `resources/js/pages/properties/{index,create,edit,show}.tsx`, `resources/js/pages/units/edit.tsx`, `tests/Feature/Portfolio/{PropertyTest,UnitTest}.php`
- Modify: `app/Modules/Portfolio/routes.php`, `app/Modules/Portfolio/PortfolioServiceProvider.php`, `app/Modules/Portfolio/Models/Landlord.php`, `resources/js/types/index.ts`, `resources/js/components/app-sidebar.tsx`

**Interfaces:**
- Consumes: `CurrentLandlord`, `LandlordAccess::isOwner()`, `CreatesLandlords`.
- Produces:
  - `Property` (`id`, `landlord_id`, `name`, `address`, `type: PropertyType`), `Property::units(): HasMany`, `Landlord::properties(): HasMany`
  - `Unit` (`id`, `landlord_id`, `property_id`, `label`), `Unit::property(): BelongsTo`
  - `PropertyType` cases `ApartmentBuilding='apartment_building'`, `House='house'`, `Commercial='commercial'`, `Mixed='mixed'`, `label(): string`, `static options(): list<array{value: string, label: string}>`
  - Routes: resource `properties` (index, create, store, show, edit, update, destroy); `properties.units.store` (POST `/properties/{property}/units`), `units.edit`, `units.update`, `units.destroy` (shallow)
  - Pages `properties/index|create|edit|show`, `units/edit`; TS types `PropertySummary`, `PropertyDetail`, `UnitRow`, `Option`

- [ ] **Step 1: Failing tests**

`tests/Feature/Portfolio/PropertyTest.php`:

```php
<?php

namespace Tests\Feature\Portfolio;

use App\Models\User;
use App\Modules\Identity\Enums\Role;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\CreatesLandlords;
use Tests\TestCase;

class PropertyTest extends TestCase
{
    use CreatesLandlords, RefreshDatabase;

    public function test_index_lists_only_own_properties_with_unit_counts(): void
    {
        $landlord = $this->createLandlord();
        $mine = Property::factory()->for($landlord)->create(['name' => 'Palm Court']);
        Unit::factory()->for($mine)->count(2)->create();
        Property::factory()->create();

        $this->actingAs($landlord->owner)->get(route('properties.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('properties/index')
                ->has('properties', 1)
                ->where('properties.0.name', 'Palm Court')
                ->where('properties.0.units_count', 2)
                ->where('landlord.id', $landlord->id));
    }

    public function test_landlord_can_create_property(): void
    {
        $landlord = $this->createLandlord();

        $response = $this->actingAs($landlord->owner)->post(route('properties.store'), [
            'name' => 'Palm Court',
            'address' => '12 Admiralty Way, Lekki',
            'type' => 'apartment_building',
        ]);

        $property = Property::firstOrFail();
        $response->assertRedirect(route('properties.show', $property));
        $this->assertSame($landlord->id, $property->landlord_id);
    }

    public function test_property_validation(): void
    {
        $landlord = $this->createLandlord();

        $this->actingAs($landlord->owner)->post(route('properties.store'), [
            'name' => '', 'address' => '', 'type' => 'castle',
        ])->assertSessionHasErrors(['name', 'address', 'type']);
    }

    public function test_landlord_can_update_and_delete_empty_property(): void
    {
        $landlord = $this->createLandlord();
        $property = Property::factory()->for($landlord)->create();

        $this->actingAs($landlord->owner)->put(route('properties.update', $property), [
            'name' => 'Renamed', 'address' => 'New address', 'type' => 'house',
        ])->assertRedirect(route('properties.show', $property));
        $this->assertSame('Renamed', $property->fresh()->name);

        $this->actingAs($landlord->owner)->delete(route('properties.destroy', $property))
            ->assertRedirect(route('properties.index'));
        $this->assertModelMissing($property);
    }

    public function test_property_with_units_cannot_be_deleted(): void
    {
        $landlord = $this->createLandlord();
        $property = Property::factory()->for($landlord)->create();
        Unit::factory()->for($property)->create();

        $this->actingAs($landlord->owner)->delete(route('properties.destroy', $property))
            ->assertSessionHasErrors('property');
        $this->assertModelExists($property);
    }

    public function test_other_landlords_property_is_forbidden(): void
    {
        $landlord = $this->createLandlord();
        $foreign = Property::factory()->create();
        $owner = $landlord->owner;

        $this->actingAs($owner)->get(route('properties.show', $foreign))->assertForbidden();
        $this->actingAs($owner)->get(route('properties.edit', $foreign))->assertForbidden();
        $this->actingAs($owner)->put(route('properties.update', $foreign), [
            'name' => 'x', 'address' => 'y', 'type' => 'house',
        ])->assertForbidden();
        $this->actingAs($owner)->delete(route('properties.destroy', $foreign))->assertForbidden();
    }

    public function test_tenant_role_cannot_access_properties(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::Tenant->value);

        $this->actingAs($user)->get(route('properties.index'))->assertForbidden();
    }

    public function test_show_lists_units(): void
    {
        $landlord = $this->createLandlord();
        $property = Property::factory()->for($landlord)->create();
        Unit::factory()->for($property)->create(['label' => 'Flat 2B']);

        $this->actingAs($landlord->owner)->get(route('properties.show', $property))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('properties/show')
                ->where('property.id', $property->id)
                ->has('units', 1)
                ->where('units.0.label', 'Flat 2B'));
    }
}
```

`tests/Feature/Portfolio/UnitTest.php`:

```php
<?php

namespace Tests\Feature\Portfolio;

use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesLandlords;
use Tests\TestCase;

class UnitTest extends TestCase
{
    use CreatesLandlords, RefreshDatabase;

    public function test_landlord_can_add_unit_to_property(): void
    {
        $landlord = $this->createLandlord();
        $property = Property::factory()->for($landlord)->create();

        $this->actingAs($landlord->owner)->post(route('properties.units.store', $property), ['label' => 'Flat 2B'])
            ->assertRedirect(route('properties.show', $property));

        $unit = Unit::firstOrFail();
        $this->assertSame('Flat 2B', $unit->label);
        $this->assertSame($landlord->id, $unit->landlord_id);
        $this->assertSame($property->id, $unit->property_id);
    }

    public function test_unit_label_unique_within_property_only(): void
    {
        $landlord = $this->createLandlord();
        $property = Property::factory()->for($landlord)->create();
        $other = Property::factory()->for($landlord)->create();
        Unit::factory()->for($property)->create(['label' => 'Flat 1']);

        $this->actingAs($landlord->owner)->post(route('properties.units.store', $property), ['label' => 'Flat 1'])
            ->assertSessionHasErrors('label');
        $this->actingAs($landlord->owner)->post(route('properties.units.store', $other), ['label' => 'Flat 1'])
            ->assertSessionHasNoErrors();
    }

    public function test_landlord_can_rename_and_delete_unit(): void
    {
        $landlord = $this->createLandlord();
        $unit = Unit::factory()->for(Property::factory()->for($landlord))->create(['label' => 'A']);

        $this->actingAs($landlord->owner)->get(route('units.edit', $unit))->assertOk();
        $this->actingAs($landlord->owner)->put(route('units.update', $unit), ['label' => 'B'])
            ->assertRedirect(route('properties.show', $unit->property_id));
        $this->assertSame('B', $unit->fresh()->label);

        $this->actingAs($landlord->owner)->delete(route('units.destroy', $unit))
            ->assertRedirect(route('properties.show', $unit->property_id));
        $this->assertModelMissing($unit);
    }

    public function test_other_landlords_units_are_forbidden(): void
    {
        $landlord = $this->createLandlord();
        $foreignProperty = Property::factory()->create();
        $foreignUnit = Unit::factory()->for($foreignProperty)->create();
        $owner = $landlord->owner;

        $this->actingAs($owner)->post(route('properties.units.store', $foreignProperty), ['label' => 'X'])->assertForbidden();
        $this->actingAs($owner)->get(route('units.edit', $foreignUnit))->assertForbidden();
        $this->actingAs($owner)->put(route('units.update', $foreignUnit), ['label' => 'X'])->assertForbidden();
        $this->actingAs($owner)->delete(route('units.destroy', $foreignUnit))->assertForbidden();
    }
}
```

Run: `php artisan test tests/Feature/Portfolio/PropertyTest.php tests/Feature/Portfolio/UnitTest.php`
Expected: FAIL (route `properties.index` not defined).

- [ ] **Step 2: Migration, enum, models, factories**

`database/migrations/2026_12_08_000002_create_properties_and_units_tables.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('properties', function (Blueprint $table) {
            $table->id();
            $table->foreignId('landlord_id')->constrained()->restrictOnDelete();
            $table->string('name', 120);
            $table->string('address', 500);
            $table->string('type', 30);
            $table->timestamps();
        });

        Schema::create('units', function (Blueprint $table) {
            $table->id();
            $table->foreignId('landlord_id')->constrained()->restrictOnDelete();
            $table->foreignId('property_id')->constrained()->restrictOnDelete();
            $table->string('label', 60);
            $table->timestamps();

            $table->unique(['property_id', 'label']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('units');
        Schema::dropIfExists('properties');
    }
};
```

`app/Modules/Portfolio/Enums/PropertyType.php`:

```php
<?php

namespace App\Modules\Portfolio\Enums;

enum PropertyType: string
{
    case ApartmentBuilding = 'apartment_building';
    case House = 'house';
    case Commercial = 'commercial';
    case Mixed = 'mixed';

    public function label(): string
    {
        return match ($this) {
            self::ApartmentBuilding => 'Apartment building',
            self::House => 'House',
            self::Commercial => 'Commercial',
            self::Mixed => 'Mixed use',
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

`app/Modules/Portfolio/Models/Property.php`:

```php
<?php

namespace App\Modules\Portfolio\Models;

use App\Modules\Portfolio\Enums\PropertyType;
use Database\Factories\PropertyFactory;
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
}
```

`app/Modules/Portfolio/Models/Unit.php`:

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

In `app/Modules/Portfolio/Models/Landlord.php` add (import `use Illuminate\Database\Eloquent\Relations\HasMany;`):

```php
    /**
     * @return HasMany<Property, $this>
     */
    public function properties(): HasMany
    {
        return $this->hasMany(Property::class);
    }
```

`database/factories/PropertyFactory.php`:

```php
<?php

namespace Database\Factories;

use App\Modules\Portfolio\Enums\PropertyType;
use App\Modules\Portfolio\Models\Landlord;
use App\Modules\Portfolio\Models\Property;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Property>
 */
class PropertyFactory extends Factory
{
    protected $model = Property::class;

    public function definition(): array
    {
        return [
            'landlord_id' => Landlord::factory(),
            'name' => fake()->streetName().' Court',
            'address' => fake()->streetAddress().', Lagos',
            'type' => PropertyType::ApartmentBuilding,
        ];
    }
}
```

`database/factories/UnitFactory.php`:

```php
<?php

namespace Database\Factories;

use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Unit>
 */
class UnitFactory extends Factory
{
    protected $model = Unit::class;

    public function definition(): array
    {
        return [
            'property_id' => Property::factory(),
            'landlord_id' => fn (array $attributes) => Property::query()->findOrFail($attributes['property_id'])->landlord_id,
            'label' => 'Flat '.fake()->unique()->numberBetween(1, 9999),
        ];
    }
}
```

Note: `Unit::factory()->for($property)` sets `property_id`; the `landlord_id` closure then reads that property's landlord.

- [ ] **Step 3: Policies, requests, controllers, routes**

`app/Modules/Portfolio/Policies/PropertyPolicy.php`:

```php
<?php

namespace App\Modules\Portfolio\Policies;

use App\Models\User;
use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Models\Property;

class PropertyPolicy
{
    public function __construct(
        private readonly LandlordAccess $access,
        private readonly CurrentLandlord $current,
    ) {}

    public function create(User $user): bool
    {
        $landlordId = $this->current->id();

        return $landlordId !== null && $this->access->isOwner($user, $landlordId);
    }

    public function view(User $user, Property $property): bool
    {
        return $this->access->isOwner($user, $property->landlord_id);
    }

    public function update(User $user, Property $property): bool
    {
        return $this->access->isOwner($user, $property->landlord_id);
    }

    public function delete(User $user, Property $property): bool
    {
        return $this->access->isOwner($user, $property->landlord_id);
    }
}
```

`app/Modules/Portfolio/Policies/UnitPolicy.php`:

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
        return $this->access->isOwner($user, $unit->landlord_id);
    }

    public function delete(User $user, Unit $unit): bool
    {
        return $this->access->isOwner($user, $unit->landlord_id);
    }
}
```

`app/Modules/Portfolio/Http/Requests/PropertyRequest.php`:

```php
<?php

namespace App\Modules\Portfolio\Http\Requests;

use App\Modules\Portfolio\Enums\PropertyType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PropertyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // Authorization happens in the controller via policies.
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'address' => ['required', 'string', 'max:500'],
            'type' => ['required', Rule::enum(PropertyType::class)],
        ];
    }
}
```

`app/Modules/Portfolio/Http/Requests/UnitRequest.php`:

```php
<?php

namespace App\Modules\Portfolio\Http\Requests;

use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UnitRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // Authorization happens in the controller via policies.
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $unit = $this->route('unit');
        $property = $this->route('property');
        $propertyId = $unit instanceof Unit ? $unit->property_id : ($property instanceof Property ? $property->id : 0);

        return [
            'label' => [
                'required', 'string', 'max:60',
                Rule::unique('units', 'label')
                    ->where('property_id', $propertyId)
                    ->ignore($unit instanceof Unit ? $unit->id : null),
            ],
        ];
    }
}
```

`app/Modules/Portfolio/Http/Controllers/PropertyController.php`:

```php
<?php

namespace App\Modules\Portfolio\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Enums\PropertyType;
use App\Modules\Portfolio\Http\Requests\PropertyRequest;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class PropertyController extends Controller
{
    public function __construct(private readonly CurrentLandlord $current) {}

    public function index(): Response
    {
        $properties = Property::query()
            ->where('landlord_id', $this->current->id())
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

        return Inertia::render('properties/index', ['properties' => $properties]);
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

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Property added.']);

        return to_route('properties.show', $property);
    }

    public function show(Property $property): Response
    {
        Gate::authorize('view', $property);

        return Inertia::render('properties/show', [
            'property' => $this->detail($property),
            'units' => $property->units()->orderBy('label')->get()->map(fn (Unit $unit) => $this->unitRow($unit)),
        ]);
    }

    public function edit(Property $property): Response
    {
        Gate::authorize('update', $property);

        return Inertia::render('properties/edit', [
            'property' => $this->detail($property),
            'types' => PropertyType::options(),
        ]);
    }

    public function update(PropertyRequest $request, Property $property): RedirectResponse
    {
        Gate::authorize('update', $property);

        $property->update($request->validated());

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Property updated.']);

        return to_route('properties.show', $property);
    }

    public function destroy(Property $property): RedirectResponse
    {
        Gate::authorize('delete', $property);

        if ($property->units()->exists()) {
            return back()->withErrors(['property' => 'Remove all units before deleting this property.']);
        }

        $property->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Property deleted.']);

        return to_route('properties.index');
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
     * @return array{id: int, label: string}
     */
    private function unitRow(Unit $unit): array
    {
        return ['id' => $unit->id, 'label' => $unit->label];
    }
}
```

`app/Modules/Portfolio/Http/Controllers/UnitController.php`:

```php
<?php

namespace App\Modules\Portfolio\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Portfolio\Http\Requests\UnitRequest;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class UnitController extends Controller
{
    public function store(UnitRequest $request, Property $property): RedirectResponse
    {
        Gate::authorize('update', $property);

        $unit = new Unit($request->validated());
        $unit->landlord_id = $property->landlord_id;
        $unit->property_id = $property->id;
        $unit->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Unit added.']);

        return to_route('properties.show', $property);
    }

    public function edit(Unit $unit): Response
    {
        Gate::authorize('update', $unit);

        return Inertia::render('units/edit', [
            'unit' => ['id' => $unit->id, 'label' => $unit->label],
            'property' => ['id' => $unit->property->id, 'name' => $unit->property->name],
        ]);
    }

    public function update(UnitRequest $request, Unit $unit): RedirectResponse
    {
        Gate::authorize('update', $unit);

        $unit->update($request->validated());

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Unit updated.']);

        return to_route('properties.show', $unit->property_id);
    }

    public function destroy(Unit $unit): RedirectResponse
    {
        Gate::authorize('delete', $unit);

        $propertyId = $unit->property_id;
        $unit->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Unit deleted.']);

        return to_route('properties.show', $propertyId);
    }
}
```

Replace `app/Modules/Portfolio/routes.php`:

```php
<?php

use App\Modules\Portfolio\Http\Controllers\PropertyController;
use App\Modules\Portfolio\Http\Controllers\UnitController;
use Illuminate\Support\Facades\Route;

// Landlord-context routes. The provider wraps this file in the landlord middleware stack.
Route::resource('properties', PropertyController::class);
Route::resource('properties.units', UnitController::class)
    ->shallow()
    ->only(['store', 'edit', 'update', 'destroy']);
```

In `PortfolioServiceProvider::boot()` add before the route registration (imports for `Gate`, `Property`, `Unit`, `PropertyPolicy`, `UnitPolicy`):

```php
        Gate::policy(Property::class, PropertyPolicy::class);
        Gate::policy(Unit::class, UnitPolicy::class);
```

- [ ] **Step 4: Frontend types and pages**

`resources/js/types/portfolio.ts`:

```ts
export type Option = { value: string; label: string };

export type PropertySummary = {
    id: number;
    name: string;
    address: string;
    type_label: string;
    units_count: number;
};

export type PropertyDetail = {
    id: number;
    name: string;
    address: string;
    type: string;
    type_label: string;
};

export type UnitRow = {
    id: number;
    label: string;
};
```

Add `export * from './portfolio';` to `resources/js/types/index.ts`.

`resources/js/pages/properties/index.tsx`:

```tsx
import { Head, Link } from '@inertiajs/react';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import { create, index, show } from '@/routes/properties';
import type { PropertySummary } from '@/types';

type Props = { properties: PropertySummary[] };

export default function PropertiesIndex({ properties }: Props) {
    return (
        <>
            <Head title="Properties" />
            <div className="space-y-6 p-4">
                <div className="flex items-start justify-between gap-4">
                    <Heading title="Properties" description="Buildings and houses you rent out" />
                    <Button asChild>
                        <Link href={create()}>Add property</Link>
                    </Button>
                </div>

                {properties.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        No properties yet. Add your first property to start adding units and tenants.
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
                                        <Link href={show(property.id)} className="font-medium hover:underline">
                                            {property.name}
                                        </Link>
                                        <div className="text-muted-foreground">{property.address}</div>
                                    </td>
                                    <td className="py-2">{property.type_label}</td>
                                    <td className="py-2">{property.units_count}</td>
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

`resources/js/pages/properties/create.tsx`:

```tsx
import { Form, Head } from '@inertiajs/react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { create, index, store } from '@/routes/properties';
import type { Option } from '@/types';

type Props = { types: Option[] };

export default function PropertiesCreate({ types }: Props) {
    return (
        <>
            <Head title="Add property" />
            <div className="max-w-xl space-y-6 p-4">
                <Heading title="Add property" />
                <Form {...store.form()} className="space-y-6">
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="name">Name</Label>
                                <Input id="name" name="name" required placeholder="Palm Court" />
                                <InputError message={errors.name} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="address">Address</Label>
                                <Input id="address" name="address" required placeholder="12 Admiralty Way, Lekki" />
                                <InputError message={errors.address} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="type">Type</Label>
                                <select
                                    id="type"
                                    name="type"
                                    required
                                    className="h-9 rounded-md border bg-transparent px-3 text-sm"
                                >
                                    {types.map((type) => (
                                        <option key={type.value} value={type.value}>
                                            {type.label}
                                        </option>
                                    ))}
                                </select>
                                <InputError message={errors.type} />
                            </div>
                            <Button disabled={processing}>Save property</Button>
                        </>
                    )}
                </Form>
            </div>
        </>
    );
}

PropertiesCreate.layout = {
    breadcrumbs: [
        { title: 'Properties', href: index() },
        { title: 'Add property', href: create() },
    ],
};
```

`resources/js/pages/properties/edit.tsx`:

```tsx
import { Form, Head } from '@inertiajs/react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { destroy, index, update } from '@/routes/properties';
import type { Option, PropertyDetail } from '@/types';

type Props = { property: PropertyDetail; types: Option[] };

export default function PropertiesEdit({ property, types }: Props) {
    return (
        <>
            <Head title={`Edit ${property.name}`} />
            <div className="max-w-xl space-y-6 p-4">
                <Heading title={`Edit ${property.name}`} />
                <Form {...update.form(property.id)} className="space-y-6">
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="name">Name</Label>
                                <Input id="name" name="name" required defaultValue={property.name} />
                                <InputError message={errors.name} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="address">Address</Label>
                                <Input id="address" name="address" required defaultValue={property.address} />
                                <InputError message={errors.address} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="type">Type</Label>
                                <select
                                    id="type"
                                    name="type"
                                    required
                                    defaultValue={property.type}
                                    className="h-9 rounded-md border bg-transparent px-3 text-sm"
                                >
                                    {types.map((type) => (
                                        <option key={type.value} value={type.value}>
                                            {type.label}
                                        </option>
                                    ))}
                                </select>
                                <InputError message={errors.type} />
                            </div>
                            <Button disabled={processing}>Save changes</Button>
                        </>
                    )}
                </Form>

                <Form {...destroy.form(property.id)} className="border-t pt-6">
                    {({ processing, errors }) => (
                        <div className="space-y-2">
                            <Button variant="destructive" disabled={processing}>
                                Delete property
                            </Button>
                            <InputError message={errors.property} />
                        </div>
                    )}
                </Form>
            </div>
        </>
    );
}

PropertiesEdit.layout = {
    breadcrumbs: [{ title: 'Properties', href: index() }],
};
```

`resources/js/pages/properties/show.tsx`:

```tsx
import { Form, Head, Link } from '@inertiajs/react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { edit, index } from '@/routes/properties';
import { store as storeUnit } from '@/routes/properties/units';
import { edit as editUnit } from '@/routes/units';
import type { PropertyDetail, UnitRow } from '@/types';

type Props = { property: PropertyDetail; units: UnitRow[] };

export default function PropertiesShow({ property, units }: Props) {
    return (
        <>
            <Head title={property.name} />
            <div className="space-y-6 p-4">
                <div className="flex items-start justify-between gap-4">
                    <Heading title={property.name} description={`${property.type_label} · ${property.address}`} />
                    <Button variant="outline" asChild>
                        <Link href={edit(property.id)}>Edit</Link>
                    </Button>
                </div>

                <section className="space-y-4">
                    <h2 className="text-lg font-semibold">Units</h2>
                    {units.length === 0 ? (
                        <p className="text-sm text-muted-foreground">No units yet.</p>
                    ) : (
                        <table className="w-full text-left text-sm">
                            <thead className="border-b text-muted-foreground">
                                <tr>
                                    <th className="py-2 font-medium">Unit</th>
                                    <th className="py-2 font-medium" />
                                </tr>
                            </thead>
                            <tbody>
                                {units.map((unit) => (
                                    <tr key={unit.id} className="border-b">
                                        <td className="py-2 font-medium">{unit.label}</td>
                                        <td className="py-2 text-right">
                                            <Link href={editUnit(unit.id)} className="text-sm hover:underline">
                                                Edit
                                            </Link>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    )}

                    <Form {...storeUnit.form(property.id)} resetOnSuccess className="flex max-w-md items-start gap-2">
                        {({ processing, errors }) => (
                            <>
                                <div className="flex-1 space-y-1">
                                    <Input name="label" required placeholder="Flat 2B" aria-label="Unit label" />
                                    <InputError message={errors.label} />
                                </div>
                                <Button disabled={processing}>Add unit</Button>
                            </>
                        )}
                    </Form>
                </section>
            </div>
        </>
    );
}

PropertiesShow.layout = {
    breadcrumbs: [{ title: 'Properties', href: index() }],
};
```

`resources/js/pages/units/edit.tsx`:

```tsx
import { Form, Head, Link } from '@inertiajs/react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { index, show } from '@/routes/properties';
import { destroy, update } from '@/routes/units';

type Props = {
    unit: { id: number; label: string };
    property: { id: number; name: string };
};

export default function UnitsEdit({ unit, property }: Props) {
    return (
        <>
            <Head title={`Edit ${unit.label}`} />
            <div className="max-w-xl space-y-6 p-4">
                <Heading title={`Edit ${unit.label}`} description={property.name} />
                <Form {...update.form(unit.id)} className="space-y-6">
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="label">Label</Label>
                                <Input id="label" name="label" required defaultValue={unit.label} />
                                <InputError message={errors.label} />
                            </div>
                            <div className="flex items-center gap-4">
                                <Button disabled={processing}>Save</Button>
                                <Link href={show(property.id)} className="text-sm hover:underline">
                                    Cancel
                                </Link>
                            </div>
                        </>
                    )}
                </Form>
                <Form {...destroy.form(unit.id)} className="border-t pt-6">
                    {({ processing, errors }) => (
                        <div className="space-y-2">
                            <Button variant="destructive" disabled={processing}>
                                Delete unit
                            </Button>
                            <InputError message={errors.unit} />
                        </div>
                    )}
                </Form>
            </div>
        </>
    );
}

UnitsEdit.layout = {
    breadcrumbs: [{ title: 'Properties', href: index() }],
};
```

Replace `resources/js/components/app-sidebar.tsx` with:

```tsx
import { Link, usePage } from '@inertiajs/react';
import { Building2, LayoutGrid } from 'lucide-react';
import AppLogo from '@/components/app-logo';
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
import { index as propertiesIndex } from '@/routes/properties';
import type { Auth, NavItem } from '@/types';

export function AppSidebar() {
    const { auth } = usePage<{ auth: Auth }>().props;

    const mainNavItems: NavItem[] = [{ title: 'Dashboard', href: dashboard(), icon: LayoutGrid }];

    if (auth.activeRole === 'landlord') {
        mainNavItems.push({ title: 'Properties', href: propertiesIndex(), icon: Building2 });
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

If `resources/js/components/nav-footer.tsx` is now unused and lint flags nothing, leave it (kit file).

Note on Wayfinder: after `npm run build`, confirm the generated modules `resources/js/routes/properties/index.ts`, `resources/js/routes/properties/units/index.ts`, `resources/js/routes/units/index.ts` export the names used above (`index, create, store, show, edit, update, destroy`; `store`; `edit, update, destroy`). If an export is named differently (for example `destroy` exported as `destroyMethod`), adjust only the import lines.

- [ ] **Step 5: Run tests, build, commit**

```bash
php artisan migrate
php artisan test tests/Feature/Portfolio
npm run check:fix && npm run build && npm run types:check
composer test
git add -A
git commit -m "feat(portfolio): properties and units"
```

---

### Task 5: Tenants (online and offline)

**Files:**
- Create: `database/migrations/2026_12_08_000003_create_tenants_table.php`, `app/Modules/Tenancy/Models/Tenant.php`, `database/factories/TenantFactory.php`, `app/Modules/Tenancy/Policies/TenantPolicy.php`, `app/Modules/Tenancy/Http/Requests/TenantRequest.php`, `app/Modules/Tenancy/Http/Controllers/TenantController.php`, `app/Modules/Tenancy/TenancyServiceProvider.php`, `app/Modules/Tenancy/routes.php`, `resources/js/pages/tenants/{index,create,edit,show}.tsx`, `tests/Feature/Tenancy/TenantTest.php`
- Modify: `bootstrap/providers.php`, `resources/js/types/portfolio.ts`, `resources/js/components/app-sidebar.tsx`

**Interfaces:**
- Consumes: `CurrentLandlord`, `LandlordAccess::allows()/isOwner()`, `LandlordPermission`, `PhoneNumber::normalize()`, `PortfolioServiceProvider::LANDLORD_MIDDLEWARE`.
- Produces:
  - `Tenant` (`id`, `landlord_id`, `user_id|null`, `name`, `phone` E.164, `email|null`), `Tenant::isOffline(): bool`
  - Resource routes `tenants.*` (index, create, store, show, edit, update, destroy)
  - TS types `TenantSummary`, `TenantDetail`

- [ ] **Step 1: Failing tests**

`tests/Feature/Tenancy/TenantTest.php`:

```php
<?php

namespace Tests\Feature\Tenancy;

use App\Models\User;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\CreatesLandlords;
use Tests\TestCase;

class TenantTest extends TestCase
{
    use CreatesLandlords, RefreshDatabase;

    public function test_landlord_can_add_offline_tenant_with_local_phone(): void
    {
        $landlord = $this->createLandlord();

        $this->actingAs($landlord->owner)->post(route('tenants.store'), [
            'name' => 'Chinedu Okafor',
            'phone' => '0803 123 4567',
            'email' => 'Chinedu@Example.com',
        ])->assertRedirect();

        $tenant = Tenant::firstOrFail();
        $this->assertSame('+2348031234567', $tenant->phone);
        $this->assertSame('chinedu@example.com', $tenant->email);
        $this->assertSame($landlord->id, $tenant->landlord_id);
        $this->assertTrue($tenant->isOffline());
    }

    public function test_phone_unique_per_landlord_but_not_across_landlords(): void
    {
        $landlord = $this->createLandlord();
        Tenant::factory()->for($landlord)->create(['phone' => '+2348031234567']);
        Tenant::factory()->create(['phone' => '+2348039999999']);

        $this->actingAs($landlord->owner)->post(route('tenants.store'), [
            'name' => 'Dup', 'phone' => '08031234567',
        ])->assertSessionHasErrors('phone');

        $this->actingAs($landlord->owner)->post(route('tenants.store'), [
            'name' => 'Shared', 'phone' => '08039999999',
        ])->assertSessionHasNoErrors();
    }

    public function test_invalid_phone_and_array_input_are_rejected(): void
    {
        $landlord = $this->createLandlord();

        $this->actingAs($landlord->owner)->post(route('tenants.store'), ['name' => 'X', 'phone' => '12345'])
            ->assertSessionHasErrors('phone');
        $this->actingAs($landlord->owner)->post(route('tenants.store'), ['name' => 'X', 'phone' => ['x']])
            ->assertSessionHasErrors('phone');
    }

    public function test_index_lists_only_own_tenants(): void
    {
        $landlord = $this->createLandlord();
        Tenant::factory()->for($landlord)->create(['name' => 'Mine']);
        Tenant::factory()->for($landlord)->create(['name' => 'Linked', 'user_id' => User::factory()]);
        Tenant::factory()->create(['name' => 'Theirs']);

        $this->actingAs($landlord->owner)->get(route('tenants.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('tenants/index')
                ->has('tenants', 2)
                ->where('tenants.0.name', 'Linked')
                ->where('tenants.0.has_account', true)
                ->where('tenants.1.name', 'Mine')
                ->where('tenants.1.has_account', false));
    }

    public function test_landlord_can_update_and_delete_tenant(): void
    {
        $landlord = $this->createLandlord();
        $tenant = Tenant::factory()->for($landlord)->create();

        $this->actingAs($landlord->owner)->put(route('tenants.update', $tenant), [
            'name' => 'New Name', 'phone' => $tenant->phone,
        ])->assertRedirect(route('tenants.show', $tenant));
        $this->assertSame('New Name', $tenant->fresh()->name);

        $this->actingAs($landlord->owner)->delete(route('tenants.destroy', $tenant))
            ->assertRedirect(route('tenants.index'));
        $this->assertModelMissing($tenant);
    }

    public function test_other_landlords_tenants_are_forbidden(): void
    {
        $landlord = $this->createLandlord();
        $foreign = Tenant::factory()->create();
        $owner = $landlord->owner;

        $this->actingAs($owner)->get(route('tenants.show', $foreign))->assertForbidden();
        $this->actingAs($owner)->get(route('tenants.edit', $foreign))->assertForbidden();
        $this->actingAs($owner)->put(route('tenants.update', $foreign), ['name' => 'x', 'phone' => '08030000000'])->assertForbidden();
        $this->actingAs($owner)->put(route('tenants.update', $foreign), ['name' => '', 'phone' => 'bad'])->assertForbidden();
        $this->actingAs($owner)->delete(route('tenants.destroy', $foreign))->assertForbidden();
    }
}
```

Run: `php artisan test tests/Feature/Tenancy/TenantTest.php`
Expected: FAIL (route `tenants.store` not defined).

- [ ] **Step 2: Migration, model, factory**

`database/migrations/2026_12_08_000003_create_tenants_table.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('landlord_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 120);
            $table->string('phone', 20);
            $table->string('email')->nullable();
            $table->timestamps();

            $table->unique(['landlord_id', 'phone']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenants');
    }
};
```

`app/Modules/Tenancy/Models/Tenant.php`:

```php
<?php

namespace App\Modules\Tenancy\Models;

use App\Models\User;
use App\Modules\Portfolio\Models\Landlord;
use Database\Factories\TenantFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $landlord_id
 * @property int|null $user_id
 * @property string $name
 * @property string $phone
 * @property string|null $email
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
}
```

`database/factories/TenantFactory.php`:

```php
<?php

namespace Database\Factories;

use App\Modules\Portfolio\Models\Landlord;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Tenant>
 */
class TenantFactory extends Factory
{
    protected $model = Tenant::class;

    public function definition(): array
    {
        return [
            'landlord_id' => Landlord::factory(),
            'user_id' => null,
            'name' => fake()->name(),
            'phone' => '+234805'.fake()->unique()->numerify('#######'),
            'email' => null,
        ];
    }
}
```

- [ ] **Step 3: Policy, request, controller, provider, routes**

`app/Modules/Tenancy/Policies/TenantPolicy.php`:

```php
<?php

namespace App\Modules\Tenancy\Policies;

use App\Models\User;
use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Tenancy\Models\Tenant;

class TenantPolicy
{
    public function __construct(
        private readonly LandlordAccess $access,
        private readonly CurrentLandlord $current,
    ) {}

    public function viewAny(User $user): bool
    {
        $id = $this->current->id();

        return $id !== null && $this->access->allows($user, $id, LandlordPermission::TenantsView);
    }

    public function create(User $user): bool
    {
        $id = $this->current->id();

        return $id !== null && $this->access->allows($user, $id, LandlordPermission::TenantsCreate);
    }

    public function view(User $user, Tenant $tenant): bool
    {
        return $this->access->allows($user, $tenant->landlord_id, LandlordPermission::TenantsView);
    }

    public function update(User $user, Tenant $tenant): bool
    {
        return $this->access->allows($user, $tenant->landlord_id, LandlordPermission::TenantsEdit);
    }

    public function delete(User $user, Tenant $tenant): bool
    {
        return $this->access->isOwner($user, $tenant->landlord_id);
    }
}
```

`app/Modules/Tenancy/Http/Requests/TenantRequest.php`:

```php
<?php

namespace App\Modules\Tenancy\Http\Requests;

use App\Modules\Identity\Support\PhoneNumber;
use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class TenantRequest extends FormRequest
{
    /**
     * Authorize before validation so foreign records never reach the validator (no data oracle).
     */
    public function authorize(): bool
    {
        $tenant = $this->route('tenant');

        return $tenant instanceof Tenant
            ? Gate::allows('update', $tenant)
            : Gate::allows('create', Tenant::class);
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
        $tenant = $this->route('tenant');

        return [
            'name' => ['required', 'string', 'max:120'],
            'phone' => [
                'required', 'string', 'phone:NG',
                Rule::unique('tenants', 'phone')
                    ->where('landlord_id', app(CurrentLandlord::class)->id())
                    ->ignore($tenant instanceof Tenant ? $tenant->id : null),
            ],
            'email' => ['nullable', 'string', 'email', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['phone.phone' => 'Enter a valid Nigerian phone number.'];
    }
}
```

`app/Modules/Tenancy/Http/Controllers/TenantController.php`:

```php
<?php

namespace App\Modules\Tenancy\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Tenancy\Http\Requests\TenantRequest;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class TenantController extends Controller
{
    public function __construct(private readonly CurrentLandlord $current) {}

    public function index(): Response
    {
        Gate::authorize('viewAny', Tenant::class);

        $tenants = Tenant::query()
            ->where('landlord_id', $this->current->id())
            ->orderBy('name')
            ->get()
            ->map(fn (Tenant $tenant) => [
                'id' => $tenant->id,
                'name' => $tenant->name,
                'phone' => $tenant->phone,
                'has_account' => ! $tenant->isOffline(),
            ]);

        return Inertia::render('tenants/index', ['tenants' => $tenants]);
    }

    public function create(): Response
    {
        Gate::authorize('create', Tenant::class);

        return Inertia::render('tenants/create');
    }

    public function store(TenantRequest $request): RedirectResponse
    {
        Gate::authorize('create', Tenant::class);

        $tenant = new Tenant($request->validated());
        $tenant->landlord_id = $this->current->get()->id;
        $tenant->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Tenant added.']);

        return to_route('tenants.show', $tenant);
    }

    public function show(Tenant $tenant): Response
    {
        Gate::authorize('view', $tenant);

        return Inertia::render('tenants/show', ['tenant' => $this->detail($tenant)]);
    }

    public function edit(Tenant $tenant): Response
    {
        Gate::authorize('update', $tenant);

        return Inertia::render('tenants/edit', ['tenant' => $this->detail($tenant)]);
    }

    public function update(TenantRequest $request, Tenant $tenant): RedirectResponse
    {
        Gate::authorize('update', $tenant);

        $tenant->update($request->validated());

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Tenant updated.']);

        return to_route('tenants.show', $tenant);
    }

    public function destroy(Tenant $tenant): RedirectResponse
    {
        Gate::authorize('delete', $tenant);

        $tenant->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Tenant deleted.']);

        return to_route('tenants.index');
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
}
```

`app/Modules/Tenancy/routes.php`:

```php
<?php

use App\Modules\Tenancy\Http\Controllers\TenantController;
use Illuminate\Support\Facades\Route;

// Landlord-context routes. The provider wraps this file in the landlord middleware stack.
Route::resource('tenants', TenantController::class);
```

`app/Modules/Tenancy/TenancyServiceProvider.php`:

```php
<?php

namespace App\Modules\Tenancy;

use App\Modules\Portfolio\PortfolioServiceProvider;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Policies\TenantPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class TenancyServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Gate::policy(Tenant::class, TenantPolicy::class);

        Route::middleware(PortfolioServiceProvider::LANDLORD_MIDDLEWARE)->group(__DIR__.'/routes.php');
    }
}
```

Add `App\Modules\Tenancy\TenancyServiceProvider::class` to `bootstrap/providers.php` after `PortfolioServiceProvider` (with `use` import).

- [ ] **Step 4: Frontend**

Append to `resources/js/types/portfolio.ts`:

```ts
export type TenantSummary = {
    id: number;
    name: string;
    phone: string;
    has_account: boolean;
};

export type TenantDetail = TenantSummary & {
    email: string | null;
};
```

`resources/js/pages/tenants/index.tsx`:

```tsx
import { Head, Link } from '@inertiajs/react';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { create, index, show } from '@/routes/tenants';
import type { TenantSummary } from '@/types';

type Props = { tenants: TenantSummary[] };

export default function TenantsIndex({ tenants }: Props) {
    return (
        <>
            <Head title="Tenants" />
            <div className="space-y-6 p-4">
                <div className="flex items-start justify-between gap-4">
                    <Heading title="Tenants" description="Everyone renting from you, with or without the app" />
                    <Button asChild>
                        <Link href={create()}>Add tenant</Link>
                    </Button>
                </div>

                {tenants.length === 0 ? (
                    <p className="text-sm text-muted-foreground">No tenants yet.</p>
                ) : (
                    <table className="w-full text-left text-sm">
                        <thead className="border-b text-muted-foreground">
                            <tr>
                                <th className="py-2 font-medium">Name</th>
                                <th className="py-2 font-medium">Phone</th>
                                <th className="py-2 font-medium">App</th>
                            </tr>
                        </thead>
                        <tbody>
                            {tenants.map((tenant) => (
                                <tr key={tenant.id} className="border-b">
                                    <td className="py-2">
                                        <Link href={show(tenant.id)} className="font-medium hover:underline">
                                            {tenant.name}
                                        </Link>
                                    </td>
                                    <td className="py-2">{tenant.phone}</td>
                                    <td className="py-2">
                                        {tenant.has_account ? (
                                            <Badge>On Ibudo</Badge>
                                        ) : (
                                            <Badge variant="outline">Offline</Badge>
                                        )}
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

TenantsIndex.layout = {
    breadcrumbs: [{ title: 'Tenants', href: index() }],
};
```

`resources/js/pages/tenants/create.tsx`:

```tsx
import { Form, Head } from '@inertiajs/react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { create, index, store } from '@/routes/tenants';

export default function TenantsCreate() {
    return (
        <>
            <Head title="Add tenant" />
            <div className="max-w-xl space-y-6 p-4">
                <Heading
                    title="Add tenant"
                    description="Tenants don't need the app. You can record their payments yourself."
                />
                <Form {...store.form()} className="space-y-6">
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="name">Full name</Label>
                                <Input id="name" name="name" required />
                                <InputError message={errors.name} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="phone">Phone number</Label>
                                <Input id="phone" name="phone" type="tel" required placeholder="0803 123 4567" />
                                <InputError message={errors.phone} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="email">Email (optional)</Label>
                                <Input id="email" name="email" type="email" />
                                <InputError message={errors.email} />
                            </div>
                            <Button disabled={processing}>Save tenant</Button>
                        </>
                    )}
                </Form>
            </div>
        </>
    );
}

TenantsCreate.layout = {
    breadcrumbs: [
        { title: 'Tenants', href: index() },
        { title: 'Add tenant', href: create() },
    ],
};
```

`resources/js/pages/tenants/edit.tsx`:

```tsx
import { Form, Head } from '@inertiajs/react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { destroy, index, update } from '@/routes/tenants';
import type { TenantDetail } from '@/types';

type Props = { tenant: TenantDetail };

export default function TenantsEdit({ tenant }: Props) {
    return (
        <>
            <Head title={`Edit ${tenant.name}`} />
            <div className="max-w-xl space-y-6 p-4">
                <Heading title={`Edit ${tenant.name}`} />
                <Form {...update.form(tenant.id)} className="space-y-6">
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="name">Full name</Label>
                                <Input id="name" name="name" required defaultValue={tenant.name} />
                                <InputError message={errors.name} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="phone">Phone number</Label>
                                <Input id="phone" name="phone" type="tel" required defaultValue={tenant.phone} />
                                <InputError message={errors.phone} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="email">Email (optional)</Label>
                                <Input id="email" name="email" type="email" defaultValue={tenant.email ?? ''} />
                                <InputError message={errors.email} />
                            </div>
                            <Button disabled={processing}>Save changes</Button>
                        </>
                    )}
                </Form>
                <Form {...destroy.form(tenant.id)} className="border-t pt-6">
                    {({ processing, errors }) => (
                        <div className="space-y-2">
                            <Button variant="destructive" disabled={processing}>
                                Delete tenant
                            </Button>
                            <InputError message={errors.tenant} />
                        </div>
                    )}
                </Form>
            </div>
        </>
    );
}

TenantsEdit.layout = {
    breadcrumbs: [{ title: 'Tenants', href: index() }],
};
```

`resources/js/pages/tenants/show.tsx`:

```tsx
import { Head, Link } from '@inertiajs/react';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { edit, index } from '@/routes/tenants';
import type { TenantDetail } from '@/types';

type Props = { tenant: TenantDetail };

export default function TenantsShow({ tenant }: Props) {
    return (
        <>
            <Head title={tenant.name} />
            <div className="space-y-6 p-4">
                <div className="flex items-start justify-between gap-4">
                    <div className="space-y-2">
                        <Heading title={tenant.name} description={[tenant.phone, tenant.email].filter(Boolean).join(' · ')} />
                        {tenant.has_account ? <Badge>On Ibudo</Badge> : <Badge variant="outline">Offline</Badge>}
                    </div>
                    <Button variant="outline" asChild>
                        <Link href={edit(tenant.id)}>Edit</Link>
                    </Button>
                </div>
            </div>
        </>
    );
}

TenantsShow.layout = {
    breadcrumbs: [{ title: 'Tenants', href: index() }],
};
```

In `resources/js/components/app-sidebar.tsx`: add `Users` to the `lucide-react` import, add `import { index as tenantsIndex } from '@/routes/tenants';`, and inside the `if (auth.activeRole === 'landlord')` block push a second item:

```tsx
        mainNavItems.push({ title: 'Tenants', href: tenantsIndex(), icon: Users });
```

- [ ] **Step 5: Run tests, build, commit**

```bash
php artisan migrate
php artisan test tests/Feature/Tenancy
npm run check:fix && npm run build && npm run types:check
composer test
git add -A
git commit -m "feat(tenancy): tenants with offline support"
```

---

### Task 6: Leases

**Files:**
- Create: `database/migrations/2026_12_08_000004_create_leases_table.php`, `app/Modules/Tenancy/Enums/{LeasePeriod,LeaseStatus}.php`, `app/Modules/Tenancy/Models/Lease.php`, `database/factories/LeaseFactory.php`, `app/Modules/Tenancy/Exceptions/LeaseOverlapException.php`, `app/Modules/Tenancy/Actions/{CreateLease,EndLease}.php`, `app/Modules/Tenancy/Policies/LeasePolicy.php`, `app/Modules/Tenancy/Http/Requests/LeaseRequest.php`, `app/Modules/Tenancy/Http/Controllers/LeaseController.php`, `app/Modules/Tenancy/Console/SyncLeaseStatuses.php`, `resources/js/lib/money.ts`, `resources/js/pages/leases/create.tsx`, `tests/Feature/Tenancy/{LeaseTest,SyncLeaseStatusesTest}.php`
- Modify: `app/Modules/Portfolio/Models/Unit.php`, `app/Modules/Tenancy/Models/Tenant.php`, `app/Modules/Tenancy/routes.php`, `app/Modules/Tenancy/TenancyServiceProvider.php`, `routes/console.php`, `app/Modules/Portfolio/Http/Controllers/{PropertyController,UnitController}.php`, `app/Modules/Tenancy/Http/Controllers/TenantController.php`, `resources/js/types/portfolio.ts`, `resources/js/pages/properties/show.tsx`, `resources/js/pages/tenants/show.tsx`, `tests/Feature/Portfolio/{PropertyTest,UnitTest}.php`, `tests/Feature/Tenancy/TenantTest.php`

**Interfaces:**
- Consumes: `Money::fromDecimal()`, `MoneyCast`, `BusinessDate::today()`, `CurrentLandlord`, `LandlordAccess::allows()`, `LandlordPermission::LeasesManage`.
- Produces:
  - `LeasePeriod` cases `Annual='annual'`, `Biannual='biannual'`, `Quarterly='quarterly'`, `Monthly='monthly'`, `label()`, `static options()`
  - `LeaseStatus` cases `Upcoming='upcoming'`, `Active='active'`, `Ended='ended'`, `static forDates(CarbonInterface $startsOn, CarbonInterface $endsOn, CarbonInterface $today): self`
  - `Lease` (`id`, `landlord_id`, `unit_id`, `tenant_id`, `starts_on`, `ends_on` (immutable dates), `rent: Money` via `rent_amount`+`currency`, `period: LeasePeriod`, `status: LeaseStatus`, `ended_at`), relations `unit()`, `tenant()`
  - `Unit::leases(): HasMany`, `Unit::activeLease(): HasOne`, `Tenant::leases(): HasMany`
  - `CreateLease::handle(Unit $unit, Tenant $tenant, CarbonImmutable $startsOn, CarbonImmutable $endsOn, LeasePeriod $period, Money $rent): Lease` (throws `LeaseOverlapException`)
  - `EndLease::handle(Lease $lease): void` (throws `LogicException` if already ended)
  - Routes `leases.create` (GET `/leases/create?unit_id=&tenant_id=`), `leases.store` (POST `/leases`), `leases.end` (POST `/leases/{lease}/end`)
  - Command `leases:sync-statuses`, scheduled daily 00:05 Africa/Lagos
  - DB invariants: one `active` lease per unit (partial unique index), `ends_on > starts_on` (check constraint)

- [ ] **Step 1: Failing tests**

`tests/Feature/Tenancy/LeaseTest.php`:

```php
<?php

namespace Tests\Feature\Tenancy;

use App\Modules\Portfolio\Models\Landlord;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\CreatesLandlords;
use Tests\TestCase;

class LeaseTest extends TestCase
{
    use CreatesLandlords, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-15 10:00:00', 'Africa/Lagos'));
    }

    /**
     * @return array{Landlord, Unit, Tenant}
     */
    private function setUpLandlord(): array
    {
        $landlord = $this->createLandlord();
        $unit = Unit::factory()->for(Property::factory()->for($landlord))->create();
        $tenant = Tenant::factory()->for($landlord)->create();

        return [$landlord, $unit, $tenant];
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Unit $unit, Tenant $tenant, array $overrides = []): array
    {
        return array_merge([
            'unit_id' => $unit->id,
            'tenant_id' => $tenant->id,
            'starts_on' => '2027-01-01',
            'ends_on' => '2027-12-31',
            'period' => 'annual',
            'rent' => '1,200,000.50',
        ], $overrides);
    }

    public function test_create_page_lists_own_units_and_tenants(): void
    {
        [$landlord, $unit, $tenant] = $this->setUpLandlord();
        Unit::factory()->create();
        Tenant::factory()->create();

        $this->actingAs($landlord->owner)->get(route('leases.create', ['unit_id' => $unit->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('leases/create')
                ->has('units', 1)
                ->has('tenants', 1)
                ->where('selectedUnitId', $unit->id)
                ->where('selectedTenantId', null));
    }

    public function test_landlord_creates_active_lease_with_parsed_rent(): void
    {
        [$landlord, $unit, $tenant] = $this->setUpLandlord();

        $this->actingAs($landlord->owner)->post(route('leases.store'), $this->payload($unit, $tenant))
            ->assertRedirect(route('tenants.show', $tenant));

        $lease = Lease::firstOrFail();
        $this->assertSame(LeaseStatus::Active, $lease->status);
        $this->assertSame(120000050, $lease->rent->amount);
        $this->assertSame('NGN', $lease->rent->currency);
        $this->assertSame($landlord->id, $lease->landlord_id);
    }

    public function test_future_lease_is_upcoming_and_past_lease_is_ended(): void
    {
        [$landlord, $unit, $tenant] = $this->setUpLandlord();
        $owner = $landlord->owner;

        $this->actingAs($owner)->post(route('leases.store'), $this->payload($unit, $tenant, [
            'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31',
        ]))->assertSessionHasNoErrors();
        $this->actingAs($owner)->post(route('leases.store'), $this->payload($unit, $tenant, [
            'starts_on' => '2027-02-01', 'ends_on' => '2028-01-31',
        ]))->assertSessionHasNoErrors();

        $this->assertSame(
            ['ended', 'upcoming'],
            Lease::orderBy('starts_on')->pluck('status')->map(fn (LeaseStatus $s) => $s->value)->all(),
        );
    }

    public function test_overlapping_lease_is_rejected(): void
    {
        [$landlord, $unit, $tenant] = $this->setUpLandlord();
        $owner = $landlord->owner;

        $this->actingAs($owner)->post(route('leases.store'), $this->payload($unit, $tenant));
        $this->actingAs($owner)->post(route('leases.store'), $this->payload($unit, $tenant, [
            'starts_on' => '2027-06-01', 'ends_on' => '2028-05-31',
        ]))->assertSessionHasErrors('starts_on');

        $this->assertSame(1, Lease::count());
    }

    public function test_validation_errors(): void
    {
        [$landlord, $unit, $tenant] = $this->setUpLandlord();

        $this->actingAs($landlord->owner)->post(route('leases.store'), $this->payload($unit, $tenant, [
            'ends_on' => '2026-12-31', 'period' => 'weekly', 'rent' => '1,5',
        ]))->assertSessionHasErrors(['ends_on', 'period', 'rent']);
    }

    public function test_cannot_use_other_landlords_unit_or_tenant(): void
    {
        [$landlord, $unit, $tenant] = $this->setUpLandlord();
        $foreignUnit = Unit::factory()->create();
        $foreignTenant = Tenant::factory()->create();

        $this->actingAs($landlord->owner)->post(route('leases.store'), $this->payload($foreignUnit, $tenant))->assertNotFound();
        $this->actingAs($landlord->owner)->post(route('leases.store'), $this->payload($unit, $foreignTenant))->assertNotFound();
        $this->assertSame(0, Lease::count());
    }

    public function test_landlord_can_end_lease(): void
    {
        [$landlord, $unit, $tenant] = $this->setUpLandlord();
        $lease = Lease::factory()->for($unit)->for($tenant)->create();

        $this->actingAs($landlord->owner)->post(route('leases.end', $lease))->assertRedirect();

        $lease->refresh();
        $this->assertSame(LeaseStatus::Ended, $lease->status);
        $this->assertNotNull($lease->ended_at);

        $this->actingAs($landlord->owner)->post(route('leases.end', $lease))->assertSessionHasErrors('lease');
    }

    public function test_cannot_end_other_landlords_lease(): void
    {
        [$landlord] = $this->setUpLandlord();
        $foreign = Lease::factory()->create();

        $this->actingAs($landlord->owner)->post(route('leases.end', $foreign))->assertForbidden();
    }

    public function test_database_allows_only_one_active_lease_per_unit(): void
    {
        $lease = Lease::factory()->create(['starts_on' => '2027-01-01', 'ends_on' => '2027-12-31']);

        $this->expectException(QueryException::class);

        Lease::factory()->for($lease->unit)->for($lease->tenant)->create([
            'starts_on' => '2028-01-01', 'ends_on' => '2028-12-31', 'status' => LeaseStatus::Active,
        ]);
    }

    public function test_unit_and_tenant_with_leases_cannot_be_deleted(): void
    {
        [$landlord, $unit, $tenant] = $this->setUpLandlord();
        Lease::factory()->for($unit)->for($tenant)->create();

        $this->actingAs($landlord->owner)->delete(route('units.destroy', $unit))->assertSessionHasErrors('unit');
        $this->actingAs($landlord->owner)->delete(route('tenants.destroy', $tenant))->assertSessionHasErrors('tenant');
        $this->assertModelExists($unit);
        $this->assertModelExists($tenant);
    }

    public function test_property_page_shows_occupancy_and_tenant_page_shows_leases(): void
    {
        [$landlord, $unit, $tenant] = $this->setUpLandlord();
        Lease::factory()->for($unit)->for($tenant)->create();

        $this->actingAs($landlord->owner)->get(route('properties.show', $unit->property_id))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('units.0.occupied', true)
                ->where('units.0.tenant_name', $tenant->name));

        $this->actingAs($landlord->owner)->get(route('tenants.show', $tenant))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('leases', 1)
                ->where('leases.0.unit_label', $unit->label)
                ->where('leases.0.status', 'active')
                ->where('leases.0.rent.amount', 120000000));
    }
}
```

`tests/Feature/Tenancy/SyncLeaseStatusesTest.php`:

```php
<?php

namespace Tests\Feature\Tenancy;

use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Models\Lease;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class SyncLeaseStatusesTest extends TestCase
{
    use RefreshDatabase;

    public function test_expired_leases_end_and_due_upcoming_leases_activate(): void
    {
        $this->travelTo(Carbon::parse('2027-01-15 10:00:00', 'Africa/Lagos'));
        $expired = Lease::factory()->create(['starts_on' => '2026-01-01', 'ends_on' => '2027-01-14', 'status' => LeaseStatus::Active]);
        $due = Lease::factory()->for($expired->unit)->for($expired->tenant)->create([
            'starts_on' => '2027-01-15', 'ends_on' => '2028-01-14', 'status' => LeaseStatus::Upcoming,
        ]);
        $future = Lease::factory()->create(['starts_on' => '2027-03-01', 'ends_on' => '2028-02-28', 'status' => LeaseStatus::Upcoming]);

        $this->artisan('leases:sync-statuses')->assertSuccessful();

        $this->assertSame(LeaseStatus::Ended, $expired->fresh()->status);
        $this->assertNotNull($expired->fresh()->ended_at);
        $this->assertSame(LeaseStatus::Active, $due->fresh()->status);
        $this->assertSame(LeaseStatus::Upcoming, $future->fresh()->status);
    }

    public function test_command_is_scheduled_daily(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('leases:sync-statuses');
    }
}
```

In `tests/Feature/Portfolio/UnitTest.php` and `tests/Feature/Tenancy/TenantTest.php` nothing changes (the guard tests live in `LeaseTest`).

Run: `php artisan test tests/Feature/Tenancy/LeaseTest.php tests/Feature/Tenancy/SyncLeaseStatusesTest.php`
Expected: FAIL (route `leases.create` not defined).

- [ ] **Step 2: Migration, enums, model, factory**

`database/migrations/2026_12_08_000004_create_leases_table.php`:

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
        Schema::create('leases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('landlord_id')->constrained()->restrictOnDelete();
            $table->foreignId('unit_id')->constrained()->restrictOnDelete();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->bigInteger('rent_amount');
            $table->char('currency', 3);
            $table->string('period', 20);
            $table->string('status', 20);
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();

            $table->index(['unit_id', 'status']);
            $table->index('tenant_id');
        });

        DB::statement("CREATE UNIQUE INDEX leases_one_active_per_unit ON leases (unit_id) WHERE status = 'active'");
        DB::statement('ALTER TABLE leases ADD CONSTRAINT leases_dates_check CHECK (ends_on > starts_on)');
        DB::statement('ALTER TABLE leases ADD CONSTRAINT leases_rent_positive CHECK (rent_amount > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('leases');
    }
};
```

`app/Modules/Tenancy/Enums/LeasePeriod.php`:

```php
<?php

namespace App\Modules\Tenancy\Enums;

enum LeasePeriod: string
{
    case Annual = 'annual';
    case Biannual = 'biannual';
    case Quarterly = 'quarterly';
    case Monthly = 'monthly';

    public function label(): string
    {
        return match ($this) {
            self::Annual => 'Yearly',
            self::Biannual => 'Every 6 months',
            self::Quarterly => 'Every 3 months',
            self::Monthly => 'Monthly',
        };
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $period) => ['value' => $period->value, 'label' => $period->label()], self::cases());
    }
}
```

`app/Modules/Tenancy/Enums/LeaseStatus.php`:

```php
<?php

namespace App\Modules\Tenancy\Enums;

use Carbon\CarbonInterface;

enum LeaseStatus: string
{
    case Upcoming = 'upcoming';
    case Active = 'active';
    case Ended = 'ended';

    public static function forDates(CarbonInterface $startsOn, CarbonInterface $endsOn, CarbonInterface $today): self
    {
        if ($startsOn->toDateString() > $today->toDateString()) {
            return self::Upcoming;
        }

        if ($endsOn->toDateString() < $today->toDateString()) {
            return self::Ended;
        }

        return self::Active;
    }
}
```

`app/Modules/Tenancy/Models/Lease.php`:

```php
<?php

namespace App\Modules\Tenancy\Models;

use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Support\Casts\MoneyCast;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Database\Factories\LeaseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $landlord_id
 * @property int $unit_id
 * @property int $tenant_id
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable $ends_on
 * @property Money $rent
 * @property LeasePeriod $period
 * @property LeaseStatus $status
 * @property Carbon|null $ended_at
 * @property-read Unit $unit
 * @property-read Tenant $tenant
 */
class Lease extends Model
{
    /** @use HasFactory<LeaseFactory> */
    use HasFactory;

    protected $fillable = ['starts_on', 'ends_on', 'period', 'rent'];

    protected function casts(): array
    {
        return [
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'period' => LeasePeriod::class,
            'status' => LeaseStatus::class,
            'ended_at' => 'datetime',
            'rent' => MoneyCast::class.':rent_amount,currency',
        ];
    }

    protected static function newFactory(): LeaseFactory
    {
        return LeaseFactory::new();
    }

    /**
     * @return BelongsTo<Unit, $this>
     */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    /**
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
```

In `app/Modules/Portfolio/Models/Unit.php` add (imports `use App\Modules\Tenancy\Enums\LeaseStatus;`, `use App\Modules\Tenancy\Models\Lease;`, `use Illuminate\Database\Eloquent\Relations\HasMany;`, `use Illuminate\Database\Eloquent\Relations\HasOne;`) and add `@property-read Lease|null $activeLease` to the docblock:

```php
    /**
     * @return HasMany<Lease, $this>
     */
    public function leases(): HasMany
    {
        return $this->hasMany(Lease::class);
    }

    /**
     * @return HasOne<Lease, $this>
     */
    public function activeLease(): HasOne
    {
        return $this->hasOne(Lease::class)->where('status', LeaseStatus::Active->value);
    }
```

In `app/Modules/Tenancy/Models/Tenant.php` add (import `use Illuminate\Database\Eloquent\Relations\HasMany;`):

```php
    /**
     * @return HasMany<Lease, $this>
     */
    public function leases(): HasMany
    {
        return $this->hasMany(Lease::class);
    }
```

`database/factories/LeaseFactory.php`:

```php
<?php

namespace Database\Factories;

use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Money;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Lease>
 */
class LeaseFactory extends Factory
{
    protected $model = Lease::class;

    public function definition(): array
    {
        return [
            'unit_id' => Unit::factory(),
            'landlord_id' => fn (array $attributes) => Unit::query()->findOrFail($attributes['unit_id'])->landlord_id,
            'tenant_id' => fn (array $attributes) => Tenant::factory()->create(['landlord_id' => $attributes['landlord_id']])->id,
            'starts_on' => '2027-01-01',
            'ends_on' => '2027-12-31',
            'rent' => Money::of(120000000, 'NGN'),
            'period' => LeasePeriod::Annual,
            'status' => LeaseStatus::Active,
        ];
    }
}
```

Note: `Lease::factory()->for($unit)->for($tenant)` overrides `unit_id` and `tenant_id`; the `tenant_id` closure only runs when no tenant is given.

- [ ] **Step 3: Actions, exception, policy, request, controller, command**

`app/Modules/Tenancy/Exceptions/LeaseOverlapException.php`:

```php
<?php

namespace App\Modules\Tenancy\Exceptions;

use RuntimeException;

final class LeaseOverlapException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('This unit already has a lease in that period.');
    }
}
```

`app/Modules/Tenancy/Actions/CreateLease.php`:

```php
<?php

namespace App\Modules\Tenancy\Actions;

use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Exceptions\LeaseOverlapException;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\BusinessDate;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class CreateLease
{
    public function handle(
        Unit $unit,
        Tenant $tenant,
        CarbonImmutable $startsOn,
        CarbonImmutable $endsOn,
        LeasePeriod $period,
        Money $rent,
    ): Lease {
        if ($unit->landlord_id !== $tenant->landlord_id) {
            throw new InvalidArgumentException('Unit and tenant belong to different landlords.');
        }

        return DB::transaction(function () use ($unit, $tenant, $startsOn, $endsOn, $period, $rent) {
            // Serialize lease creation per unit.
            Unit::query()->whereKey($unit->id)->lockForUpdate()->firstOrFail();

            $overlaps = Lease::query()
                ->where('unit_id', $unit->id)
                ->where('status', '!=', LeaseStatus::Ended->value)
                ->where('starts_on', '<=', $endsOn->toDateString())
                ->where('ends_on', '>=', $startsOn->toDateString())
                ->exists();

            if ($overlaps) {
                throw new LeaseOverlapException;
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
                'status' => LeaseStatus::forDates($startsOn, $endsOn, BusinessDate::today()),
            ]);
            $lease->save();

            return $lease;
        });
    }
}
```

`app/Modules/Tenancy/Actions/EndLease.php`:

```php
<?php

namespace App\Modules\Tenancy\Actions;

use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Models\Lease;
use LogicException;

final class EndLease
{
    public function handle(Lease $lease): void
    {
        if ($lease->status === LeaseStatus::Ended) {
            throw new LogicException('This lease has already ended.');
        }

        $lease->forceFill(['status' => LeaseStatus::Ended, 'ended_at' => now()])->save();
    }
}
```

`app/Modules/Tenancy/Policies/LeasePolicy.php`:

```php
<?php

namespace App\Modules\Tenancy\Policies;

use App\Models\User;
use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Tenancy\Models\Lease;

class LeasePolicy
{
    public function __construct(
        private readonly LandlordAccess $access,
        private readonly CurrentLandlord $current,
    ) {}

    public function create(User $user): bool
    {
        $id = $this->current->id();

        return $id !== null && $this->access->allows($user, $id, LandlordPermission::LeasesManage);
    }

    public function update(User $user, Lease $lease): bool
    {
        return $this->access->allows($user, $lease->landlord_id, LandlordPermission::LeasesManage);
    }
}
```

`app/Modules/Tenancy/Http/Requests/LeaseRequest.php`:

```php
<?php

namespace App\Modules\Tenancy\Http\Requests;

use App\Modules\Tenancy\Enums\LeasePeriod;
use App\Modules\Tenancy\Models\Lease;
use App\Support\Money;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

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
            'rent' => [
                'required', 'string',
                function (string $attribute, mixed $value, Closure $fail): void {
                    try {
                        $amount = Money::fromDecimal((string) $value, 'NGN');
                    } catch (InvalidArgumentException) {
                        $fail('Enter an amount in naira, e.g. 1,200,000 or 1200000.50.');

                        return;
                    }

                    if ($amount->amount <= 0) {
                        $fail('Rent must be more than zero.');
                    }
                },
            ],
        ];
    }
}
```

`app/Modules/Tenancy/Http/Controllers/LeaseController.php`:

```php
<?php

namespace App\Modules\Tenancy\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Portfolio\Access\CurrentLandlord;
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
    public function __construct(private readonly CurrentLandlord $current) {}

    public function create(Request $request): Response
    {
        Gate::authorize('create', Lease::class);

        $landlordId = $this->current->id();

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

        $tenants = Tenant::query()
            ->where('landlord_id', $landlordId)
            ->orderBy('name')
            ->get(['id', 'name', 'phone'])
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

        $landlord = $this->current->get();
        $data = $request->validated();

        $unit = Unit::query()->where('landlord_id', $landlord->id)->findOrFail($data['unit_id']);
        $tenant = Tenant::query()->where('landlord_id', $landlord->id)->findOrFail($data['tenant_id']);

        try {
            $createLease->handle(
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

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Lease created.']);

        return to_route('tenants.show', $tenant);
    }

    public function end(Lease $lease, EndLease $endLease): RedirectResponse
    {
        Gate::authorize('update', $lease);

        try {
            $endLease->handle($lease);
        } catch (LogicException $e) {
            return back()->withErrors(['lease' => $e->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Lease ended.']);

        return back();
    }
}
```

`app/Modules/Tenancy/Console/SyncLeaseStatuses.php`:

```php
<?php

namespace App\Modules\Tenancy\Console;

use App\Modules\Tenancy\Enums\LeaseStatus;
use App\Modules\Tenancy\Models\Lease;
use App\Support\BusinessDate;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;

class SyncLeaseStatuses extends Command
{
    protected $signature = 'leases:sync-statuses';

    protected $description = 'End expired leases and activate leases whose start date has arrived';

    public function handle(): int
    {
        $today = BusinessDate::today()->toDateString();

        $ended = Lease::query()
            ->whereIn('status', [LeaseStatus::Active->value, LeaseStatus::Upcoming->value])
            ->where('ends_on', '<', $today)
            ->update(['status' => LeaseStatus::Ended->value, 'ended_at' => now()]);

        $activated = 0;

        Lease::query()
            ->where('status', LeaseStatus::Upcoming->value)
            ->where('starts_on', '<=', $today)
            ->orderBy('id')
            ->each(function (Lease $lease) use (&$activated) {
                try {
                    $lease->forceFill(['status' => LeaseStatus::Active])->save();
                    $activated++;
                } catch (UniqueConstraintViolationException) {
                    $this->warn("Lease {$lease->id} not activated: unit {$lease->unit_id} already has an active lease.");
                }
            });

        $this->info("Ended {$ended} lease(s), activated {$activated} lease(s).");

        return self::SUCCESS;
    }
}
```

Replace `app/Modules/Tenancy/routes.php`:

```php
<?php

use App\Modules\Tenancy\Http\Controllers\LeaseController;
use App\Modules\Tenancy\Http\Controllers\TenantController;
use Illuminate\Support\Facades\Route;

// Landlord-context routes. The provider wraps this file in the landlord middleware stack.
Route::resource('tenants', TenantController::class);

Route::get('leases/create', [LeaseController::class, 'create'])->name('leases.create');
Route::post('leases', [LeaseController::class, 'store'])->name('leases.store');
Route::post('leases/{lease}/end', [LeaseController::class, 'end'])->name('leases.end');
```

In `TenancyServiceProvider::boot()` add `Gate::policy(Lease::class, LeasePolicy::class);` and:

```php
        if ($this->app->runningInConsole()) {
            $this->commands([SyncLeaseStatuses::class]);
        }
```

(imports for `Lease`, `LeasePolicy`, `SyncLeaseStatuses`).

Append to `routes/console.php` (import `use Illuminate\Support\Facades\Schedule;` if not present):

```php
Schedule::command('leases:sync-statuses')
    ->dailyAt('00:05')
    ->timezone((string) config('ibudo.timezone'))
    ->withoutOverlapping();
```

- [ ] **Step 4: Delete guards and occupancy/lease data on existing pages**

In `UnitController::destroy()` insert before `$propertyId = $unit->property_id;`:

```php
        if ($unit->leases()->exists()) {
            return back()->withErrors(['unit' => 'This unit has lease history and cannot be deleted.']);
        }
```

In `TenantController::destroy()` insert before `$tenant->delete();`:

```php
        if ($tenant->leases()->exists()) {
            return back()->withErrors(['tenant' => 'This tenant has lease history and cannot be deleted.']);
        }
```

In `PropertyController::show()` change the units query to eager-load the active lease and tenant:

```php
            'units' => $property->units()->with('activeLease.tenant')->orderBy('label')->get()->map(fn (Unit $unit) => $this->unitRow($unit)),
```

and replace `unitRow()` with:

```php
    /**
     * @return array{id: int, label: string, occupied: bool, tenant_name: string|null}
     */
    private function unitRow(Unit $unit): array
    {
        return [
            'id' => $unit->id,
            'label' => $unit->label,
            'occupied' => $unit->activeLease !== null,
            'tenant_name' => $unit->activeLease?->tenant->name,
        ];
    }
```

In `TenantController::show()` replace the render call with (imports `use App\Modules\Tenancy\Enums\LeaseStatus;`, `use App\Modules\Tenancy\Models\Lease;`):

```php
        return Inertia::render('tenants/show', [
            'tenant' => $this->detail($tenant),
            'leases' => $tenant->leases()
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
                    'can_end' => $lease->status !== LeaseStatus::Ended,
                ]),
        ]);
```

- [ ] **Step 5: Frontend**

`resources/js/lib/money.ts`:

```ts
import type { Money } from '@/types';

export function formatMoney(money: Money): string {
    return new Intl.NumberFormat('en-NG', { style: 'currency', currency: money.currency }).format(money.amount / 100);
}
```

Append to `resources/js/types/portfolio.ts`, and change `UnitRow` to include occupancy:

```ts
export type Money = { amount: number; currency: string };

export type LeaseRow = {
    id: number;
    unit_label: string;
    property_name: string;
    starts_on: string;
    ends_on: string;
    period_label: string;
    rent: Money;
    status: 'upcoming' | 'active' | 'ended';
    can_end: boolean;
};

export type SelectOption = { id: number; label: string };
```

and replace the `UnitRow` type with:

```ts
export type UnitRow = {
    id: number;
    label: string;
    occupied: boolean;
    tenant_name: string | null;
};
```

`resources/js/pages/leases/create.tsx`:

```tsx
import { Form, Head } from '@inertiajs/react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { store } from '@/routes/leases';
import { index as tenantsIndex } from '@/routes/tenants';
import type { Option, SelectOption } from '@/types';

type Props = {
    units: (SelectOption & { occupied: boolean })[];
    tenants: SelectOption[];
    periods: Option[];
    selectedUnitId: number | null;
    selectedTenantId: number | null;
};

const selectClass = 'h-9 rounded-md border bg-transparent px-3 text-sm';

export default function LeasesCreate({ units, tenants, periods, selectedUnitId, selectedTenantId }: Props) {
    return (
        <>
            <Head title="New lease" />
            <div className="max-w-xl space-y-6 p-4">
                <Heading title="New lease" description="Link a tenant to a unit for a rent period." />
                <Form {...store.form()} className="space-y-6">
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="unit_id">Unit</Label>
                                <select id="unit_id" name="unit_id" required defaultValue={selectedUnitId ?? ''} className={selectClass}>
                                    <option value="" disabled>
                                        Choose a unit
                                    </option>
                                    {units.map((unit) => (
                                        <option key={unit.id} value={unit.id}>
                                            {unit.label}
                                            {unit.occupied ? ' (occupied)' : ''}
                                        </option>
                                    ))}
                                </select>
                                <InputError message={errors.unit_id} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="tenant_id">Tenant</Label>
                                <select id="tenant_id" name="tenant_id" required defaultValue={selectedTenantId ?? ''} className={selectClass}>
                                    <option value="" disabled>
                                        Choose a tenant
                                    </option>
                                    {tenants.map((tenant) => (
                                        <option key={tenant.id} value={tenant.id}>
                                            {tenant.label}
                                        </option>
                                    ))}
                                </select>
                                <InputError message={errors.tenant_id} />
                            </div>
                            <div className="grid grid-cols-2 gap-4">
                                <div className="grid gap-2">
                                    <Label htmlFor="starts_on">Starts</Label>
                                    <Input id="starts_on" name="starts_on" type="date" required />
                                    <InputError message={errors.starts_on} />
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="ends_on">Ends</Label>
                                    <Input id="ends_on" name="ends_on" type="date" required />
                                    <InputError message={errors.ends_on} />
                                </div>
                            </div>
                            <div className="grid grid-cols-2 gap-4">
                                <div className="grid gap-2">
                                    <Label htmlFor="rent">Rent per period (₦)</Label>
                                    <Input id="rent" name="rent" inputMode="decimal" required placeholder="1,200,000" />
                                    <InputError message={errors.rent} />
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="period">Paid</Label>
                                    <select id="period" name="period" required defaultValue="annual" className={selectClass}>
                                        {periods.map((period) => (
                                            <option key={period.value} value={period.value}>
                                                {period.label}
                                            </option>
                                        ))}
                                    </select>
                                    <InputError message={errors.period} />
                                </div>
                            </div>
                            <Button disabled={processing}>Create lease</Button>
                        </>
                    )}
                </Form>
            </div>
        </>
    );
}

LeasesCreate.layout = {
    breadcrumbs: [{ title: 'Tenants', href: tenantsIndex() }],
};
```

Replace `resources/js/pages/tenants/show.tsx` with:

```tsx
import { Form, Head, Link } from '@inertiajs/react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatMoney } from '@/lib/money';
import { create as createLease, end } from '@/routes/leases';
import { edit, index } from '@/routes/tenants';
import type { LeaseRow, TenantDetail } from '@/types';

type Props = { tenant: TenantDetail; leases: LeaseRow[] };

const statusVariant = { active: 'default', upcoming: 'secondary', ended: 'outline' } as const;

export default function TenantsShow({ tenant, leases }: Props) {
    return (
        <>
            <Head title={tenant.name} />
            <div className="space-y-6 p-4">
                <div className="flex items-start justify-between gap-4">
                    <div className="space-y-2">
                        <Heading title={tenant.name} description={[tenant.phone, tenant.email].filter(Boolean).join(' · ')} />
                        {tenant.has_account ? <Badge>On Ibudo</Badge> : <Badge variant="outline">Offline</Badge>}
                    </div>
                    <div className="flex gap-2">
                        <Button asChild>
                            <Link href={createLease({ query: { tenant_id: tenant.id } })}>New lease</Link>
                        </Button>
                        <Button variant="outline" asChild>
                            <Link href={edit(tenant.id)}>Edit</Link>
                        </Button>
                    </div>
                </div>

                <section className="space-y-4">
                    <h2 className="text-lg font-semibold">Leases</h2>
                    {leases.length === 0 ? (
                        <p className="text-sm text-muted-foreground">No leases yet.</p>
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
                                            <div className="font-medium">{lease.unit_label}</div>
                                            <div className="text-muted-foreground">{lease.property_name}</div>
                                        </td>
                                        <td className="py-2">
                                            {lease.starts_on} to {lease.ends_on}
                                        </td>
                                        <td className="py-2">
                                            {formatMoney(lease.rent)}
                                            <div className="text-muted-foreground">{lease.period_label}</div>
                                        </td>
                                        <td className="py-2">
                                            <Badge variant={statusVariant[lease.status]}>{lease.status}</Badge>
                                        </td>
                                        <td className="py-2 text-right">
                                            {lease.can_end && (
                                                <Form {...end.form(lease.id)}>
                                                    {({ processing, errors }) => (
                                                        <>
                                                            <Button size="sm" variant="outline" disabled={processing}>
                                                                End lease
                                                            </Button>
                                                            <InputError message={errors.lease} />
                                                        </>
                                                    )}
                                                </Form>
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

In `resources/js/pages/properties/show.tsx`:
- add imports `import { Badge } from '@/components/ui/badge';` and `import { create as createLease } from '@/routes/leases';`
- replace the header row `<th className="py-2 font-medium">Unit</th>` with `<th className="py-2 font-medium">Unit</th><th className="py-2 font-medium">Occupancy</th>`
- replace the row cell `<td className="py-2 font-medium">{unit.label}</td>` with:

```tsx
                                        <td className="py-2 font-medium">{unit.label}</td>
                                        <td className="py-2">
                                            {unit.occupied ? (
                                                <Badge>{unit.tenant_name}</Badge>
                                            ) : (
                                                <Link href={createLease({ query: { unit_id: unit.id } })} className="text-sm hover:underline">
                                                    Vacant · add lease
                                                </Link>
                                            )}
                                        </td>
```

Note on Wayfinder query options: `createLease({ query: { unit_id: 1 } })` is Wayfinder's options form for parameterless routes. If types reject it, check the generated `resources/js/routes/leases/index.ts` signature and use its query-option form; change nothing else.

- [ ] **Step 6: Run tests, build, commit**

```bash
php artisan migrate
php artisan test tests/Feature/Tenancy tests/Feature/Portfolio
npm run check:fix && npm run build && npm run types:check
composer test
git add -A
git commit -m "feat(tenancy): leases with overlap protection and daily status sync"
```

---

### Task 7: Landlord dashboard and deferred Phase 1 UI items

**Files:**
- Create: `app/Modules/Tenancy/Queries/LandlordOverview.php`, `app/Http/Controllers/DashboardController.php`, `resources/js/pages/landlord/dashboard.tsx`, `tests/Feature/LandlordDashboardTest.php`, `tests/Unit/Identity/OtpThrottledExceptionTest.php`
- Modify: `routes/web.php`, `app/Modules/Identity/Otp/OtpThrottledException.php`, `app/Modules/Identity/Http/Controllers/PhoneVerificationController.php`, `app/Modules/Identity/Support/PhoneNumber.php`, `tests/Unit/Identity/PhoneNumberTest.php`, `app/Modules/Identity/Http/Controllers/PasswordResetController.php`, `resources/js/pages/auth/reset-password.tsx`, `tests/Feature/Identity/PhonePasswordResetTest.php`

**Interfaces:**
- Consumes: `LandlordResolver::forOwner()`, `CurrentLandlord::set()`, `BusinessDate::today()`, `Lease`, `Unit`, `Tenant`, `Property`.
- Produces:
  - `LandlordOverview::for(Landlord $landlord): array{properties: int, units: int, occupied_units: int, vacant_units: int, tenants: int, offline_tenants: int, active_leases: int, ending_soon: list<array{lease_id: int, tenant_id: int, tenant_name: string, unit_label: string, property_name: string, ends_on: string}>}` (ending soon = active leases ending within 60 days, soonest first, max 10)
  - `DashboardController` (invokable) for route `dashboard`: landlord active role → `landlord/dashboard` with `overview`; otherwise `dashboard`
  - `OtpThrottledException::humanRetryAfter(): string`
  - `PhoneNumber::mask(string $e164): string` (`+2348031234567` → `+234803****567`)
  - Reset page prop `maskedPhone: string`

- [ ] **Step 1: Failing tests**

`tests/Feature/LandlordDashboardTest.php`:

```php
<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Portfolio\Models\Property;
use App\Modules\Portfolio\Models\Unit;
use App\Modules\Tenancy\Models\Lease;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\CreatesLandlords;
use Tests\TestCase;

class LandlordDashboardTest extends TestCase
{
    use CreatesLandlords, RefreshDatabase;

    public function test_landlord_sees_portfolio_overview(): void
    {
        $this->travelTo(Carbon::parse('2027-11-15 10:00:00', 'Africa/Lagos'));
        $landlord = $this->createLandlord();
        $property = Property::factory()->for($landlord)->create(['name' => 'Palm Court']);
        $occupied = Unit::factory()->for($property)->create(['label' => 'Flat 1']);
        Unit::factory()->for($property)->create();
        $tenant = Tenant::factory()->for($landlord)->create(['name' => 'Chinedu']);
        Tenant::factory()->for($landlord)->create(['user_id' => User::factory()]);
        Lease::factory()->for($occupied)->for($tenant)->create(['starts_on' => '2027-01-01', 'ends_on' => '2027-12-31']);
        Property::factory()->create(); // another landlord's data

        $this->actingAs($landlord->owner)->get(route('dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('landlord/dashboard')
                ->where('overview.properties', 1)
                ->where('overview.units', 2)
                ->where('overview.occupied_units', 1)
                ->where('overview.vacant_units', 1)
                ->where('overview.tenants', 2)
                ->where('overview.offline_tenants', 1)
                ->where('overview.active_leases', 1)
                ->has('overview.ending_soon', 1)
                ->where('overview.ending_soon.0.tenant_name', 'Chinedu')
                ->where('overview.ending_soon.0.unit_label', 'Flat 1')
                ->where('overview.ending_soon.0.ends_on', '2027-12-31')
                ->where('landlord.id', $landlord->id));
    }

    public function test_user_without_landlord_role_sees_generic_dashboard(): void
    {
        $this->actingAs(User::factory()->create())->get(route('dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page->component('dashboard'));
    }
}
```

`tests/Unit/Identity/OtpThrottledExceptionTest.php`:

```php
<?php

namespace Tests\Unit\Identity;

use App\Modules\Identity\Otp\OtpThrottledException;
use PHPUnit\Framework\TestCase;

class OtpThrottledExceptionTest extends TestCase
{
    public function test_human_retry_after(): void
    {
        $this->assertSame('30 seconds', (new OtpThrottledException(30))->humanRetryAfter());
        $this->assertSame('1 second', (new OtpThrottledException(1))->humanRetryAfter());
        $this->assertSame('1 minute', (new OtpThrottledException(60))->humanRetryAfter());
        $this->assertSame('3 minutes', (new OtpThrottledException(150))->humanRetryAfter());
        $this->assertSame('1 hour', (new OtpThrottledException(3600))->humanRetryAfter());
        $this->assertSame('24 hours', (new OtpThrottledException(86400))->humanRetryAfter());
    }
}
```

Append to `tests/Unit/Identity/PhoneNumberTest.php` (inside the class):

```php
    public function test_mask_hides_middle_digits(): void
    {
        $this->assertSame('+234803****567', PhoneNumber::mask('+2348031234567'));
    }
```

Append to `tests/Feature/Identity/PhonePasswordResetTest.php` (inside the class):

```php
    public function test_reset_page_shows_masked_phone(): void
    {
        $this->post(route('password.email'), ['phone' => '08031234567']);

        $this->get(route('password.reset'))
            ->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page
                ->component('auth/reset-password')
                ->where('maskedPhone', '+234803****567'));
    }
```

Run: `php artisan test tests/Feature/LandlordDashboardTest.php tests/Unit/Identity tests/Feature/Identity/PhonePasswordResetTest.php`
Expected: FAIL.

- [ ] **Step 2: Overview query and dashboard controller**

`app/Modules/Tenancy/Queries/LandlordOverview.php`:

```php
<?php

namespace App\Modules\Tenancy\Queries;

use App\Modules\Portfolio\Models\Landlord;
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
     * @return array{properties: int, units: int, occupied_units: int, vacant_units: int, tenants: int, offline_tenants: int, active_leases: int, ending_soon: list<array{lease_id: int, tenant_id: int, tenant_name: string, unit_label: string, property_name: string, ends_on: string}>}
     */
    public function for(Landlord $landlord): array
    {
        $id = $landlord->id;
        $today = BusinessDate::today();

        $units = Unit::query()->where('landlord_id', $id)->count();
        $activeLeases = Lease::query()->where('landlord_id', $id)->where('status', LeaseStatus::Active->value);
        // The leases_one_active_per_unit index guarantees one active lease per unit.
        $occupied = (clone $activeLeases)->count();

        $endingSoon = (clone $activeLeases)
            ->whereBetween('ends_on', [$today->toDateString(), $today->addDays(self::ENDING_SOON_DAYS)->toDateString()])
            ->with(['tenant', 'unit.property'])
            ->orderBy('ends_on')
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
            ->values()
            ->all();

        return [
            'properties' => Property::query()->where('landlord_id', $id)->count(),
            'units' => $units,
            'occupied_units' => $occupied,
            'vacant_units' => $units - $occupied,
            'tenants' => Tenant::query()->where('landlord_id', $id)->count(),
            'offline_tenants' => Tenant::query()->where('landlord_id', $id)->whereNull('user_id')->count(),
            'active_leases' => (clone $activeLeases)->count(),
            'ending_soon' => $endingSoon,
        ];
    }
}
```

`app/Http/Controllers/DashboardController.php`:

```php
<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Modules\Identity\Enums\Role;
use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Access\LandlordResolver;
use App\Modules\Tenancy\Queries\LandlordOverview;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(
        Request $request,
        LandlordResolver $resolver,
        CurrentLandlord $current,
        LandlordOverview $overview,
    ): Response {
        $user = $request->user();

        if ($user instanceof User && $user->activeRole() === Role::Landlord) {
            $landlord = $resolver->forOwner($user);
            $current->set($landlord);

            return Inertia::render('landlord/dashboard', ['overview' => $overview->for($landlord)]);
        }

        return Inertia::render('dashboard');
    }
}
```

Replace `routes/web.php`:

```php
<?php

use App\Http\Controllers\DashboardController;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'welcome')->name('home');

Route::middleware(['auth', 'phone.verified'])->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');
});

require __DIR__.'/settings.php';
```

`resources/js/pages/landlord/dashboard.tsx`:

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
    ending_soon: {
        lease_id: number;
        tenant_id: number;
        tenant_name: string;
        unit_label: string;
        property_name: string;
        ends_on: string;
    }[];
};

function Stat({ label, value, hint }: { label: string; value: number; hint?: string }) {
    return (
        <Card>
            <CardHeader className="pb-2">
                <CardTitle className="text-sm font-medium text-muted-foreground">{label}</CardTitle>
            </CardHeader>
            <CardContent>
                <div className="text-3xl font-semibold tabular-nums">{value}</div>
                {hint && <p className="mt-1 text-xs text-muted-foreground">{hint}</p>}
            </CardContent>
        </Card>
    );
}

export default function LandlordDashboard({ overview }: { overview: Overview }) {
    return (
        <>
            <Head title="Dashboard" />
            <div className="space-y-6 p-4">
                <Heading title="Overview" />

                {overview.properties === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        Start by <Link href={propertiesIndex()} className="underline">adding a property</Link>.
                    </p>
                ) : (
                    <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        <Stat label="Properties" value={overview.properties} />
                        <Stat label="Units" value={overview.units} hint={`${overview.vacant_units} vacant`} />
                        <Stat label="Occupied" value={overview.occupied_units} hint={`${overview.active_leases} active leases`} />
                        <Stat label="Tenants" value={overview.tenants} hint={`${overview.offline_tenants} offline`} />
                    </div>
                )}

                <section className="space-y-2">
                    <h2 className="text-lg font-semibold">Leases ending in the next 60 days</h2>
                    {overview.ending_soon.length === 0 ? (
                        <p className="text-sm text-muted-foreground">None.</p>
                    ) : (
                        <ul className="divide-y rounded-md border text-sm">
                            {overview.ending_soon.map((lease) => (
                                <li key={lease.lease_id} className="flex items-center justify-between p-3">
                                    <div>
                                        <Link href={showTenant(lease.tenant_id)} className="font-medium hover:underline">
                                            {lease.tenant_name}
                                        </Link>
                                        <div className="text-muted-foreground">
                                            {lease.property_name} · {lease.unit_label}
                                        </div>
                                    </div>
                                    <div className="tabular-nums">{lease.ends_on}</div>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
            </div>
        </>
    );
}

LandlordDashboard.layout = {
    breadcrumbs: [{ title: 'Dashboard', href: dashboard() }],
};
```

- [ ] **Step 3: Deferred Phase 1 UI items**

In `app/Modules/Identity/Otp/OtpThrottledException.php` add:

```php
    public function humanRetryAfter(): string
    {
        $seconds = max(1, $this->retryAfterSeconds);

        if ($seconds < 60) {
            return $seconds.' '.($seconds === 1 ? 'second' : 'seconds');
        }

        if ($seconds < 3600) {
            $minutes = (int) ceil($seconds / 60);

            return $minutes.' '.($minutes === 1 ? 'minute' : 'minutes');
        }

        $hours = (int) ceil($seconds / 3600);

        return $hours.' '.($hours === 1 ? 'hour' : 'hours');
    }
```

In `app/Modules/Identity/Http/Controllers/PhoneVerificationController.php`, change the throttle message to:

```php
            return back()->withErrors(['code' => "Please wait {$e->humanRetryAfter()} before requesting a new code."]);
```

In `app/Modules/Identity/Support/PhoneNumber.php` add:

```php
    /**
     * Mask an E.164 number for display: keep the country code and network prefix plus the last 3 digits.
     */
    public static function mask(string $e164): string
    {
        $visibleStart = 7;
        $visibleEnd = 3;
        $hidden = max(0, strlen($e164) - $visibleStart - $visibleEnd);

        return substr($e164, 0, $visibleStart).str_repeat('*', $hidden).substr($e164, -$visibleEnd);
    }
```

In `app/Modules/Identity/Http/Controllers/PasswordResetController.php` `edit()`, add `'maskedPhone' => PhoneNumber::mask($phone),` to the props passed to `Inertia::render('auth/reset-password', [...])`, where `$phone` is the phone read from the session (the method already redirects when it is missing).

In `resources/js/pages/auth/reset-password.tsx`: add `maskedPhone: string;` to the `Props` type, destructure `maskedPhone` in the component signature, and render directly above the `<Form`:

```tsx
            <p className="mb-4 text-center text-sm text-muted-foreground">Code sent to {maskedPhone}</p>
```

- [ ] **Step 4: Run tests, build, commit**

```bash
php artisan test
npm run check:fix && npm run build && npm run types:check
composer test
git add -A
git commit -m "feat: landlord dashboard overview; readable OTP wait times; masked phone on reset"
```

---

## Phase 2a Done When

- `composer ci:check` passes locally and in CI.
- Manual smoke (`composer dev`, log in as `+2348000000001` / `password`): add a property, add two units, add an offline tenant with a local phone number, create a lease for one unit (rent `1,200,000`), see the unit marked occupied, see the dashboard counts and the ending-soon list, end the lease.
