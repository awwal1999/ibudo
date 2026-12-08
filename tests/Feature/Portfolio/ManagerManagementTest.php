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
use Illuminate\Support\Facades\DB;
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
        $this->actingAs($owner)->post(route('managers.store'), $this->invitePayload(['permissions' => ['reports.view']]))
            ->assertSessionHasErrors('permissions.0');
        $this->actingAs($owner)->post(route('managers.store'), $this->invitePayload(['permissions' => ['leases.manage']]))
            ->assertSessionHasErrors(['permissions' => 'Tenant, lease, charge and payment actions need "View tenants".']);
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

    public function test_permission_list_only_returns_assignable_permissions(): void
    {
        $landlord = $this->createLandlord();
        $assignment = $this->createManager($landlord);
        $assignment->forceFill(['permissions' => ['tenants.view', 'reports.view', 'bogus', 'leases.manage']])->save();

        $this->assertSame(
            [LandlordPermission::TenantsView, LandlordPermission::LeasesManage],
            $assignment->fresh()?->permissionList(),
        );
    }

    public function test_update_validates_ownership_assignable_permissions_and_dependency(): void
    {
        $landlord = $this->createLandlord();
        $foreign = Property::factory()->create();
        $assignment = $this->createManager($landlord, ManagerScope::All, [LandlordPermission::TenantsView]);
        $owner = $landlord->owner;

        $this->actingAs($owner)->put(route('managers.update', $assignment), ['scope' => 'selected', 'property_ids' => [$foreign->id]])
            ->assertSessionHasErrors(['property_ids.0' => 'Choose properties from your own portfolio.']);
        $this->actingAs($owner)->put(route('managers.update', $assignment), ['scope' => 'all', 'permissions' => ['tenants.view', 'reports.view']])
            ->assertSessionHasErrors('permissions.1');
        foreach (['tenants.create', 'tenants.edit', 'leases.manage'] as $dependent) {
            $this->actingAs($owner)->put(route('managers.update', $assignment), ['scope' => 'all', 'permissions' => [$dependent]])
                ->assertSessionHasErrors(['permissions' => 'Tenant, lease, charge and payment actions need "View tenants".']);
        }

        $this->assertSame(['tenants.view'], $assignment->fresh()?->permissions);
        $this->assertSame(0, AuditLog::query()->where('action', 'manager.updated')->count());
    }

    public function test_acceptance_ignores_foreign_properties_and_unassignable_permissions_in_the_payload(): void
    {
        $landlord = $this->createLandlord();
        $own = Property::factory()->for($landlord)->create();
        $foreign = Property::factory()->create();
        $user = User::factory()->create(['phone' => self::PHONE]);
        $invite = Invite::factory()->create([
            'landlord_id' => $landlord->id,
            'inviter_user_id' => $landlord->owner_user_id,
            'phone' => self::PHONE,
            'token_hash' => Invite::hashToken('tampered-payload-token'),
            'payload' => ['scope' => 'selected', 'property_ids' => [$foreign->id, $own->id], 'permissions' => ['tenants.view', 'reports.view', 'bogus']],
        ]);

        app(AcceptInvite::class)->handle($invite, 'tampered-payload-token', $user);

        $assignment = ManagerAssignment::query()->active()->where('manager_user_id', $user->id)->firstOrFail();
        $this->assertSame(['tenants.view'], $assignment->permissions);
        $this->assertSame([$own->id], $assignment->properties()->pluck('properties.id')->all());
    }

    public function test_concurrent_duplicate_acceptance_reports_already_managing(): void
    {
        $landlord = $this->createLandlord();
        $user = User::factory()->create(['phone' => self::PHONE]);
        $invite = Invite::factory()->create([
            'landlord_id' => $landlord->id,
            'inviter_user_id' => $landlord->owner_user_id,
            'phone' => self::PHONE,
            'token_hash' => Invite::hashToken('race-token'),
            'payload' => ['scope' => 'all', 'property_ids' => [], 'permissions' => []],
        ]);

        // Simulate a concurrent acceptance committing its active assignment between the lookup and the insert.
        ManagerAssignment::creating(function (ManagerAssignment $assignment) use ($landlord, $user): void {
            DB::table('manager_assignments')->insert([
                'manager_user_id' => $user->id,
                'landlord_id' => $landlord->id,
                'scope' => 'all',
                'permissions' => '[]',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        try {
            app(AcceptInvite::class)->handle($invite, 'race-token', $user);
            $this->fail('Expected InviteUnavailableException.');
        } catch (InviteUnavailableException $e) {
            $this->assertSame('You already manage this landlord.', $e->getMessage());
        }

        $this->assertNull($invite->fresh()?->accepted_at);
    }

    public function test_nested_permissions_input_is_a_validation_error_not_a_server_error(): void
    {
        $landlord = $this->createLandlord();

        $this->actingAs($landlord->owner)->post(route('managers.store'), $this->invitePayload(['permissions' => [['x']]]))
            ->assertSessionHasErrors('permissions.0');

        $this->assertDatabaseCount('invites', 0);
    }

    public function test_resending_an_invite_that_is_no_longer_open_shows_an_error_instead_of_failing(): void
    {
        $landlord = $this->createLandlord();
        $invite = Invite::factory()->create(['landlord_id' => $landlord->id, 'inviter_user_id' => $landlord->owner_user_id]);

        // Accepted between the controller's open check and the locked re-check inside InviteService::resend().
        Invite::updating(function (Invite $model) use ($invite): void {
            if ($model->id === $invite->id && $model->isDirty('token_hash')) {
                throw new \LogicException('Only open invites can be resent.');
            }
        });

        $this->actingAs($landlord->owner)->post(route('manager-invites.resend', $invite))
            ->assertRedirect(route('managers.index'))
            ->assertInertiaFlash('toast', ['type' => 'error', 'message' => 'This invite is no longer open.']);

        $this->assertSame(0, AuditLog::query()->where('action', 'manager.invite_resent')->count());
    }

    public function test_owner_cannot_touch_another_landlords_assignments_or_invites(): void
    {
        $a = $this->createLandlord();
        $b = $this->createLandlord();
        $assignment = $this->createManager($a, ManagerScope::All, [LandlordPermission::TenantsView]);
        $invite = Invite::factory()->create(['landlord_id' => $a->id, 'inviter_user_id' => $a->owner_user_id]);

        $this->actingAs($b->owner)->get(route('managers.edit', $assignment))->assertForbidden();
        $this->actingAs($b->owner)->put(route('managers.update', $assignment), ['scope' => 'all', 'permissions' => []])->assertForbidden();
        $this->actingAs($b->owner)->delete(route('managers.destroy', $assignment))->assertForbidden();
        $this->actingAs($b->owner)->delete(route('manager-invites.destroy', $invite))->assertNotFound();

        $this->assertNull($assignment->fresh()?->revoked_at);
        $this->assertSame(['tenants.view'], $assignment->fresh()?->permissions);
        $this->assertNull($invite->fresh()?->revoked_at);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_selected_invite_whose_properties_are_all_gone_is_refused(): void
    {
        $landlord = $this->createLandlord();
        $foreign = Property::factory()->create();
        $user = User::factory()->create(['phone' => self::PHONE]);
        $invite = Invite::factory()->create([
            'landlord_id' => $landlord->id,
            'inviter_user_id' => $landlord->owner_user_id,
            'phone' => self::PHONE,
            'token_hash' => Invite::hashToken('gone-properties-token'),
            'payload' => ['scope' => 'selected', 'property_ids' => [$foreign->id, 999999], 'permissions' => ['tenants.view']],
        ]);

        try {
            app(AcceptInvite::class)->handle($invite, 'gone-properties-token', $user);
            $this->fail('Expected InviteUnavailableException.');
        } catch (InviteUnavailableException $e) {
            $this->assertSame('The properties in this invite no longer exist.', $e->getMessage());
        }

        $this->assertSame(0, ManagerAssignment::query()->count());
        $this->assertNull($invite->fresh()?->accepted_at);
        $this->assertFalse(User::query()->findOrFail($user->id)->hasRole(Role::Manager->value));
    }

    public function test_invite_resend_and_revoke_audits_record_the_previous_expiry(): void
    {
        $landlord = $this->createLandlord();
        $owner = $landlord->owner;
        $this->actingAs($owner)->post(route('managers.store'), $this->invitePayload());
        $invite = Invite::query()->firstOrFail();
        $firstExpiry = $invite->expires_at->toIso8601String();

        $this->travel(2)->days();
        $this->actingAs($owner)->post(route('manager-invites.resend', $invite));
        $secondExpiry = $invite->fresh()?->expires_at->toIso8601String();
        $this->actingAs($owner)->delete(route('manager-invites.destroy', $invite));

        $resent = AuditLog::query()->where('action', 'manager.invite_resent')->firstOrFail();
        $this->assertSame(['expires_at' => $firstExpiry], $resent->before);
        $revoked = AuditLog::query()->where('action', 'manager.invite_revoked')->firstOrFail();
        $this->assertSame(['expires_at' => $secondExpiry], $revoked->before);
        $this->assertNotSame($firstExpiry, $secondExpiry);
    }

    public function test_accepting_while_already_managing_records_the_previous_access(): void
    {
        $landlord = $this->createLandlord();
        $a = Property::factory()->for($landlord)->create();
        $assignment = $this->createManager($landlord, ManagerScope::Selected, [LandlordPermission::TenantsView], [$a]);
        $user = $assignment->manager;
        $invite = Invite::factory()->create([
            'landlord_id' => $landlord->id,
            'inviter_user_id' => $landlord->owner_user_id,
            'phone' => $user->phone,
            'token_hash' => Invite::hashToken('upgrade-token'),
            'payload' => ['scope' => 'all', 'property_ids' => [], 'permissions' => ['tenants.view', 'leases.manage']],
        ]);

        app(AcceptInvite::class)->handle($invite, 'upgrade-token', $user);

        $log = AuditLog::query()->where('action', 'manager.assigned')->firstOrFail();
        $this->assertEquals(['scope' => 'selected', 'property_ids' => [$a->id], 'permissions' => ['tenants.view']], $log->before);
        $this->assertSame('all', $log->after['scope'] ?? null);
        $this->assertSame($assignment->id, $log->subject_id);
    }

    public function test_fresh_acceptance_has_no_before_state(): void
    {
        $landlord = $this->createLandlord();
        $user = User::factory()->create(['phone' => self::PHONE]);
        $invite = Invite::factory()->create([
            'landlord_id' => $landlord->id,
            'inviter_user_id' => $landlord->owner_user_id,
            'phone' => self::PHONE,
            'token_hash' => Invite::hashToken('fresh-token'),
            'payload' => ['scope' => 'all', 'property_ids' => [], 'permissions' => []],
        ]);

        app(AcceptInvite::class)->handle($invite, 'fresh-token', $user);

        $this->assertEmpty(AuditLog::query()->where('action', 'manager.assigned')->firstOrFail()->before);
    }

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
}
