<?php

namespace Tests\Feature\Portfolio;

use App\Models\User;
use App\Modules\Admin\Audit\AuditLogger;
use App\Modules\Identity\Enums\Role;
use App\Modules\Portfolio\Access\CurrentLandlord;
use App\Modules\Portfolio\Access\LandlordAccess;
use App\Modules\Portfolio\Access\LandlordResolver;
use App\Modules\Portfolio\Enums\LandlordPermission;
use App\Modules\Portfolio\Models\Landlord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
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

    public function test_resolved_landlord_has_defaults_in_memory(): void
    {
        $user = $this->landlordUser();

        $landlord = app(LandlordResolver::class)->forOwner($user);

        $this->assertSame('NG', $landlord->country);
        $this->assertSame('NGN', $landlord->currency);
        $this->assertSame('unverified', $landlord->kyc_status);
        $this->assertFalse($landlord->payouts_enabled);
        $this->assertSame(30, $landlord->invoice_lead_days);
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

    public function test_shared_landlord_prop_is_null_outside_landlord_routes(): void
    {
        $landlord = $this->createLandlord();

        $this->actingAs($landlord->owner)->get(route('profile.edit'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('landlord', null));
    }
}
