<?php

namespace App\Modules\Identity\Listeners;

use App\Models\User;
use App\Modules\Identity\Enums\OtpPurpose;
use App\Modules\Identity\Otp\OtpService;
use App\Modules\Identity\Otp\OtpThrottledException;
use Illuminate\Auth\Events\Registered;

class SendPhoneVerificationCode
{
    public function __construct(private readonly OtpService $otp) {}

    public function handle(Registered $event): void
    {
        $user = $event->user;

        if (! $user instanceof User || $user->hasVerifiedPhone()) {
            return;
        }

        try {
            $this->otp->send($user->phone, OtpPurpose::Verify);
        } catch (OtpThrottledException) {
            // A code was sent within the last minute; the user can resend from the notice page.
        }
    }
}
