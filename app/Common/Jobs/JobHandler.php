<?php

declare(strict_types=1);

namespace App\Common\Jobs;

/**
 * Traitement d'une tâche de fond. Une exception provoque un nouvel essai, plus tard,
 * jusqu'au nombre maximal d'essais.
 */
interface JobHandler
{
    /** @param array<string, mixed> $payload */
    public function handle(array $payload): void;
}
