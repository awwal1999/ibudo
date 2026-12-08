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

    private function token(): string
    {
        return (string) $this->sms->lastInviteTokenFor(self::PHONE);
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
                app(AcceptInvite::class)->handle($invite, $this->token(), $user);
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

        app(AcceptInvite::class)->handle($invite, $this->token(), $user);
        app(AcceptInvite::class)->handle($invite, $this->token(), $user);

        $fresh = $invite->fresh();
        $this->assertSame(['manager'], $user->fresh()?->getRoleNames()->all());
        $this->assertCount(1, $this->handler->accepted);
        $this->assertSame(InviteStatus::Accepted, $fresh?->status());
        $this->assertSame($user->id, $fresh?->accepted_user_id);
    }

    public function test_used_expired_and_revoked_invites_cannot_be_accepted(): void
    {
        $user = User::factory()->create(['phone' => self::PHONE]);
        $attrs = fn (string $t) => ['phone' => self::PHONE, 'token_hash' => Invite::hashToken($t)];
        $used = Invite::factory()->accepted(User::factory()->create())->create($attrs('used'));
        $expired = Invite::factory()->expired()->create($attrs('expired'));
        $revoked = Invite::factory()->revoked()->create($attrs('revoked'));

        foreach ([[$used, 'used', 'This invite has already been used.'], [$expired, 'expired', 'This invite has expired. Ask for a new one.'], [$revoked, 'revoked', 'This invite was cancelled.']] as [$invite, $tok, $message]) {
            try {
                app(AcceptInvite::class)->handle($invite, $tok, $user);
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
        $invite = Invite::factory()->create(['phone' => self::PHONE, 'role' => Role::Landlord, 'token_hash' => Invite::hashToken('tok')]);

        try {
            app(AcceptInvite::class)->handle($invite, 'tok', $user);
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
            app(AcceptInvite::class)->handle($invite, $this->token(), $user);
            $this->fail('Expected the handler to refuse.');
        } catch (InviteUnavailableException $e) {
            $this->assertSame('Nope.', $e->getMessage());
        }

        $this->assertFalse($user->fresh()?->hasRole(Role::Manager->value));
        $this->assertNotContains(Role::Manager->value, $user->getRoleNames()->all());
        $this->assertFalse($user->hasRole(Role::Manager->value));
        $this->assertTrue($invite->fresh()?->isPending());
    }

    public function test_accept_rechecks_the_token_under_the_lock(): void
    {
        $invite = $this->invite();
        $tokenA = $this->token();
        $loaded = app(InviteService::class)->findByToken($tokenA);
        $user = User::factory()->create(['phone' => self::PHONE]);

        app(InviteService::class)->resend($invite);
        $tokenB = $this->token();
        $this->assertNotSame($tokenA, $tokenB);

        try {
            app(AcceptInvite::class)->handle($loaded, $tokenA, $user);
            $this->fail('Expected the rotated token to be refused.');
        } catch (InviteUnavailableException) {
            $this->assertSame([], $this->handler->accepted);
            $this->assertTrue($invite->fresh()?->isPending());
        }

        app(AcceptInvite::class)->handle($loaded, $tokenB, $user);
        $this->assertSame(InviteStatus::Accepted, $invite->fresh()?->status());
    }

    public function test_resend_refuses_revoked_and_accepted_invites_without_sending_sms(): void
    {
        $revoked = $this->invite();
        app(InviteService::class)->revoke($revoked);
        $accepted = Invite::factory()->accepted(User::factory()->create())->create(['phone' => self::PHONE]);
        $before = count($this->sms->sent);

        foreach ([$revoked, $accepted] as $invite) {
            try {
                app(InviteService::class)->resend($invite);
                $this->fail('Expected LogicException.');
            } catch (\LogicException) {
            }
        }

        $this->assertCount($before, $this->sms->sent);
    }

    public function test_resend_rechecks_state_from_the_database_not_the_stale_model(): void
    {
        $invite = $this->invite();
        $stale = Invite::query()->findOrFail($invite->id);
        app(InviteService::class)->revoke($invite);
        $before = count($this->sms->sent);

        try {
            app(InviteService::class)->resend($stale);
            $this->fail('Expected LogicException.');
        } catch (\LogicException) {
        }

        $this->assertCount($before, $this->sms->sent);
    }

    public function test_create_with_an_unregistered_handler_writes_and_revokes_nothing(): void
    {
        $existing = $this->invite();
        $handlers = new InviteHandlers($this->app);
        $service = new InviteService($this->sms, $handlers);

        try {
            $service->create($existing->inviter, $existing->landlord_id, Role::Manager, self::PHONE);
            $this->fail('Expected LogicException.');
        } catch (\LogicException) {
        }

        $this->assertSame(1, Invite::query()->count());
        $this->assertTrue($existing->fresh()?->isPending());
    }

    public function test_create_rejects_non_e164_phones(): void
    {
        $landlord = Landlord::factory()->create();

        foreach (['08061234567', '+0806123456', '+234 806 123', '2348061234567', "+2348061234567\n"] as $phone) {
            try {
                app(InviteService::class)->create($landlord->owner, $landlord->id, Role::Manager, $phone);
                $this->fail("Expected rejection of [{$phone}].");
            } catch (InvalidArgumentException) {
            }
        }

        $this->assertSame(0, Invite::query()->count());
    }

    public function test_a_targeted_reissue_with_a_different_phone_revokes_the_first(): void
    {
        $landlord = Landlord::factory()->create();
        $service = app(InviteService::class);
        $first = $service->create($landlord->owner, $landlord->id, Role::Manager, self::PHONE, null, 'tenant', 42);

        $second = $service->create($landlord->owner, $landlord->id, Role::Manager, '+2348067777777', null, 'tenant', 42);

        $this->assertSame(InviteStatus::Revoked, $first->fresh()?->status());
        $this->assertTrue($second->fresh()?->isPending());
    }

    public function test_a_targetless_invite_only_revokes_targetless_invites_for_the_same_phone(): void
    {
        $landlord = Landlord::factory()->create();
        $service = app(InviteService::class);
        $otherPhone = $service->create($landlord->owner, $landlord->id, Role::Manager, '+2348067777777');
        $targeted = $service->create($landlord->owner, $landlord->id, Role::Manager, self::PHONE, null, 'tenant', 42);

        $service->create($landlord->owner, $landlord->id, Role::Manager, self::PHONE);

        $this->assertTrue($otherPhone->fresh()?->isPending());
        $this->assertTrue($targeted->fresh()?->isPending());
    }

    public function test_superseding_is_scoped_to_the_landlord(): void
    {
        $first = Landlord::factory()->create();
        $second = Landlord::factory()->create();
        $service = app(InviteService::class);
        $targeted = $service->create($first->owner, $first->id, Role::Manager, self::PHONE, null, 'tenant', 42);
        $targetless = $service->create($first->owner, $first->id, Role::Manager, self::PHONE);

        $service->create($second->owner, $second->id, Role::Manager, self::PHONE, null, 'tenant', 42);
        $service->create($second->owner, $second->id, Role::Manager, self::PHONE);

        $this->assertTrue($targeted->fresh()?->isPending());
        $this->assertTrue($targetless->fresh()?->isPending());
    }
}
