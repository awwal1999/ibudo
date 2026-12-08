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
