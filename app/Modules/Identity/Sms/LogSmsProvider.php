<?php

namespace App\Modules\Identity\Sms;

use App\Modules\Identity\Contracts\SmsProvider;
use Illuminate\Support\Facades\Log;

final class LogSmsProvider implements SmsProvider
{
    public function send(string $toE164, string $message): void
    {
        Log::info('SMS', ['to' => $toE164, 'message' => $message]);
    }
}
