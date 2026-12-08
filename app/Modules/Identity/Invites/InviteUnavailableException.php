<?php

namespace App\Modules\Identity\Invites;

use App\Modules\Identity\Enums\InviteStatus;
use RuntimeException;

class InviteUnavailableException extends RuntimeException
{
    public static function forStatus(InviteStatus $status): self
    {
        return new self(match ($status) {
            InviteStatus::Accepted => 'This invite has already been used.',
            InviteStatus::Revoked => 'This invite was cancelled.',
            InviteStatus::Expired => 'This invite has expired. Ask for a new one.',
            InviteStatus::Pending => 'This invite cannot be accepted.',
        });
    }
}
