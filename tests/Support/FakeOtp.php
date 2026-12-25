<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Integrations\Teeeotp\OtpProvider;
use App\Integrations\Teeeotp\OtpUnavailable;

/** Doublure de teeeotp : le code envoyé est connu du test. */
final class FakeOtp implements OtpProvider
{
    /** @var list<array{phone:string, requestId:string, code:string}> */
    public array $sent = [];
    public bool $down = false;

    public function send(string $phone, string $purpose): string
    {
        if ($this->down) {
            throw new OtpUnavailable('réseau SMS indisponible');
        }
        $requestId = 'req_' . (count($this->sent) + 1);
        $this->sent[] = ['phone' => $phone, 'requestId' => $requestId, 'code' => sprintf('%06d', 100000 + count($this->sent))];

        return $requestId;
    }

    public function verify(string $requestId, string $code): bool
    {
        foreach ($this->sent as $sms) {
            if ($sms['requestId'] === $requestId) {
                return hash_equals($sms['code'], $code);
            }
        }

        return false;
    }

    public function lastCode(): string
    {
        return $this->sent[array_key_last($this->sent)]['code'];
    }
}
