<?php

namespace Tests\Fakes;

use App\Modules\Identity\Contracts\SmsProvider;

final class FakeSmsProvider implements SmsProvider
{
    /** @var list<array{to: string, message: string}> */
    public array $sent = [];

    public function send(string $toE164, string $message): void
    {
        $this->sent[] = ['to' => $toE164, 'message' => $message];
    }

    public function lastCodeFor(string $phone): ?string
    {
        foreach (array_reverse($this->sent) as $sms) {
            if ($sms['to'] === $phone && preg_match('/\b(\d{6})\b/', $sms['message'], $m) === 1) {
                return $m[1];
            }
        }

        return null;
    }
}
