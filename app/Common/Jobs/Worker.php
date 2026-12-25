<?php

declare(strict_types=1);

namespace App\Common\Jobs;

use Throwable;

/**
 * Exécute les tâches dues pendant un temps limité (le cron passe chaque minute :
 * on s'arrête avant pour ne jamais chevaucher deux passages trop longtemps).
 */
final class Worker
{
    /** @param array<string, JobHandler|callable():JobHandler> $handlers nom => traitement */
    public function __construct(private Queue $queue, private array $handlers)
    {
    }

    /** @return array{done:int, failed:int} */
    public function run(string $queue = 'default', float $budgetSeconds = 50.0, int $maxJobs = 500): array
    {
        $start = microtime(true);
        $done = 0;
        $failed = 0;
        while ($done + $failed < $maxJobs && (microtime(true) - $start) < $budgetSeconds) {
            $job = $this->queue->reserve($queue);
            if ($job === null) {
                break;
            }
            try {
                $this->handler($job['handler'])->handle($job['payload']);
                $this->queue->complete($job['id']);
                $done++;
            } catch (Throwable $e) {
                $this->queue->fail($job['id'], $job['attempts'], $job['max_attempts'], $e::class . ': ' . $e->getMessage());
                $failed++;
            }
        }

        return ['done' => $done, 'failed' => $failed];
    }

    private function handler(string $name): JobHandler
    {
        if (!isset($this->handlers[$name])) {
            throw new \RuntimeException("Aucun traitement déclaré pour « $name »");
        }
        $handler = $this->handlers[$name];
        if (!$handler instanceof JobHandler) {
            $handler = $handler();
            $this->handlers[$name] = $handler;
        }

        return $handler;
    }
}
