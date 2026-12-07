<?php

namespace App\Modules\Identity\Enums;

enum OtpPurpose: string
{
    case Verify = 'verify';
    case PasswordReset = 'password_reset';
}
