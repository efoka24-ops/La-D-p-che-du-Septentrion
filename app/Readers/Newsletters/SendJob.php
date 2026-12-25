<?php

declare(strict_types=1);

namespace App\Readers\Newsletters;

use App\Common\Jobs\JobHandler;

/** Job « lettres.envoyer » : un paquet par minute jusqu'à la fin de l'édition. */
final class SendJob implements JobHandler
{
    public function __construct(private Editions $editions)
    {
    }

    public function handle(array $payload): void
    {
        $id = (int) ($payload['edition_id'] ?? 0);
        if ($id > 0 && !$this->editions->deliverPacket($id)) {
            $this->editions->continueLater($id);
        }
    }
}
