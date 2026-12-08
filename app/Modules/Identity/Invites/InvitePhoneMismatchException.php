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
