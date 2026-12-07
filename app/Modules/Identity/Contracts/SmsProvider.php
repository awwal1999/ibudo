<?php

namespace App\Modules\Identity\Contracts;

interface SmsProvider
{
    public function send(string $toE164, string $message): void;
}
