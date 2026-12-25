<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Integrations\Teeeotp\SmsSender;

/** SMS gardés en mémoire pour les tests. */
final class FakeSms implements SmsSender
{
    /** @var list<array{phone: string, message: string}> */
    public array $sent = [];

    public function send(string $phone, string $message): bool
    {
        $this->sent[] = ['phone' => $phone, 'message' => $message];

        return true;
    }

    /** @return list<array{phone: string, message: string}> */
    public function to(string $phone): array
    {
        return array_values(array_filter($this->sent, fn ($s) => $s['phone'] === $phone));
    }
}
