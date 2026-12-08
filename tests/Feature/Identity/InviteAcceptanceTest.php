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

    public function test_accept_errors_return_to_the_invite_page(): void
    {
        $token = $this->issue();
        $other = User::factory()->create(['phone' => '+2348069999999']);

        $this->actingAs($other)->from(route('dashboard'))->post(route('invites.accept', $token))
            ->assertRedirect(route('invites.show', $token))
            ->assertSessionHasErrors('invite');
    }

    public function test_mismatched_user_logs_out_from_the_invite_and_returns_to_it_after_signing_in(): void
    {
        $token = $this->issue();
        $other = User::factory()->create(['phone' => '+2348069999999']);
        User::factory()->create(['phone' => self::PHONE]);

        $this->actingAs($other)->post(route('invites.logout', $token))->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertSame(route('invites.show', $token), session('url.intended'));

        $this->post(route('login.store'), ['phone' => '0806 123 4567', 'password' => 'password'])
            ->assertRedirect(route('invites.show', $token));
    }
}
