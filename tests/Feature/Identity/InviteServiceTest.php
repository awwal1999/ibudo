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
