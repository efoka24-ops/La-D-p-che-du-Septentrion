<?php

declare(strict_types=1);

namespace App\Import;

use App\Common\Jobs\JobHandler;
use App\Common\Jobs\Queue;

/**
 * Job « reprise.importer » : un paquet de 200 articles par passage du cron, puis la suite est remise
 * dans la file. Ainsi l'import tient dans les limites de temps de Camoo, sans ligne de commande.
 */
final class ImportJob implements JobHandler
{
    public function __construct(private Reprise $reprise, private Queue $queue)
    {
    }

    public function handle(array $payload): void
    {
        $batch = (int) ($payload['batch_id'] ?? 0);
        if ($batch > 0 && !$this->reprise->runPacket($batch)) {
            $this->queue->push(Reprise::JOB, ['batch_id' => $batch]);
        }
    }
}
