<?php

declare(strict_types=1);

namespace App\Readers\Alerts;

use App\Common\Jobs\JobHandler;

/** Job « alertes.envoyer » : 200 navigateurs par passage, la suite est remise dans la file. */
final class AlertJob implements JobHandler
{
    public function __construct(private Alerts $alerts)
    {
    }

    public function handle(array $payload): void
    {
        $id = (int) ($payload['alert_id'] ?? 0);
        if ($id > 0 && !$this->alerts->sendPacket($id)) {
            $this->alerts->continueSending($id);
        }
    }
}
