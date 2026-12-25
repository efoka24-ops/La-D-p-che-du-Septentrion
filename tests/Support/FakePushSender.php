<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Integrations\Push\PushSender;

/** Service de notification simulé : note les navigateurs réveillés, répond « parti » sauf indication contraire. */
final class FakePushSender implements PushSender
{
    /** @var list<string> */
    public array $woken = [];
    /** @var array<string, string> réponse par point d'accès */
    public array $responses = [];

    public function wake(string $endpoint): string
    {
        $this->woken[] = $endpoint;

        return $this->responses[$endpoint] ?? self::SENT;
    }
}
