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
