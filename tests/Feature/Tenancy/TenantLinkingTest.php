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

    public function test_manager_phone_change_revokes_open_invites_and_is_audited(): void
    {
        [$landlord, $tenant] = $this->offlineTenantWithLease();
        $editor = $this->createManager($landlord, ManagerScope::All, [LandlordPermission::TenantsView, LandlordPermission::TenantsEdit])->manager;
        $this->inviteFor($tenant, $editor);
        $invite = Invite::query()->firstOrFail();

        $this->actingAs($editor)->put(route('tenants.update', $tenant), ['name' => $tenant->name, 'phone' => '0805 999 0000'])
            ->assertRedirect(route('tenants.show', $tenant));

        $this->assertNotNull($invite->fresh()?->revoked_at);
        $log = AuditLog::query()->where('action', 'tenant.invite_revoked')->firstOrFail();
        $this->assertSame($editor->id, $log->actor_user_id);
        $this->assertSame($landlord->id, $log->landlord_id);
        $this->assertSame($tenant->id, $log->subject_id);
        $this->assertEquals(['reason' => 'phone_changed', 'invite_ids' => [$invite->id]], $log->after);
    }

    public function test_owner_phone_change_audits_revocation_only_when_an_invite_was_open(): void
    {
        [$landlord, $tenant] = $this->offlineTenantWithLease();
        $owner = $landlord->owner;

        $this->actingAs($owner)->put(route('tenants.update', $tenant), ['name' => $tenant->name, 'phone' => '0805 999 0000']);
        $this->assertSame(0, AuditLog::query()->where('action', 'tenant.invite_revoked')->count());

        $this->actingAs($owner)->post(route('tenants.invite.store', $tenant));
        $this->actingAs($owner)->put(route('tenants.update', $tenant), ['name' => $tenant->name, 'phone' => '0805 999 1111']);

        $log = AuditLog::query()->where('action', 'tenant.invite_revoked')->firstOrFail();
        $this->assertSame($owner->id, $log->actor_user_id);
        $this->assertSame($landlord->id, $log->landlord_id);
        $this->assertSame('phone_changed', $log->after['reason'] ?? null);
        $this->assertSame(1, AuditLog::query()->where('action', 'tenant.invite_revoked')->count());
    }

    public function test_cancelling_when_no_invite_is_open_records_nothing(): void
    {
        [$landlord, $tenant] = $this->offlineTenantWithLease();

        $this->actingAs($landlord->owner)->delete(route('tenants.invite.destroy', $tenant))
            ->assertRedirect(route('tenants.show', $tenant))
            ->assertInertiaFlash('toast', ['type' => 'info', 'message' => 'No open invite.']);

        $this->assertSame(0, AuditLog::query()->where('action', 'tenant.invite_revoked')->count());
    }

    public function test_cancelling_an_open_invite_audits_actor_and_landlord(): void
    {
        [$landlord, $tenant] = $this->offlineTenantWithLease();
        $this->actingAs($landlord->owner)->post(route('tenants.invite.store', $tenant));
        $invite = Invite::query()->firstOrFail();

        $this->actingAs($landlord->owner)->delete(route('tenants.invite.destroy', $tenant))
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Invite cancelled.']);

        $log = AuditLog::query()->where('action', 'tenant.invite_revoked')->firstOrFail();
        $this->assertSame($landlord->owner_user_id, $log->actor_user_id);
        $this->assertSame($landlord->id, $log->landlord_id);
        $this->assertSame([$invite->id], $log->after['invite_ids'] ?? null);
    }

    public function test_inviting_a_tenant_with_a_legacy_non_e164_phone_is_a_form_error(): void
    {
        [$landlord, $tenant] = $this->offlineTenantWithLease();
        $tenant->forceFill(['phone' => '08051234567'])->save();

        $this->actingAs($landlord->owner)->from(route('tenants.show', $tenant))->post(route('tenants.invite.store', $tenant))
            ->assertRedirect(route('tenants.show', $tenant))
            ->assertSessionHasErrors('phone');

        $this->assertDatabaseCount('invites', 0);
    }

    public function test_link_is_refused_when_the_user_is_already_linked_to_another_tenant_of_the_landlord(): void
    {
        [$landlord, $tenant] = $this->offlineTenantWithLease();
        $user = User::factory()->create(['phone' => self::PHONE]);
        Tenant::factory()->for($landlord)->create(['user_id' => $user->id]);
        $token = $this->inviteFor($tenant, $landlord->owner);

        $this->actingAs($user)->post(route('invites.accept', $token))
            ->assertRedirect(route('invites.show', $token))
            ->assertSessionHasErrors(['invite' => 'Your account is already linked to another tenant record for this landlord.']);

        $this->assertNull($tenant->fresh()?->user_id);
        $this->assertFalse(User::query()->findOrFail($user->id)->hasRole(Role::Tenant->value));
    }

    public function test_my_homes_excludes_another_users_tenancy_at_a_different_landlord(): void
    {
        [, $tenant] = $this->offlineTenantWithLease(null, 'Palm Court');
        [, $other] = $this->offlineTenantWithLease($this->createLandlord(), 'Lekki Gardens');
        $user = User::factory()->create();
        $user->assignRole(Role::Tenant->value);
        $user->switchRole(Role::Tenant);
        $tenant->forceFill(['user_id' => $user->id])->save();
        $other->forceFill(['user_id' => User::factory()->create()->id])->save();

        $this->actingAs($user)->get(route('tenant.homes'))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('homes', 1)->where('homes.0.property_name', 'Palm Court'));
    }
}
