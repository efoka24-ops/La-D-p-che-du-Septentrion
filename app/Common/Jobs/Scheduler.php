<?php

declare(strict_types=1);

namespace App\Common\Jobs;

use App\Common\Clock;
use App\Common\Time;
use PDO;
use Throwable;

/**
 * Tâches périodiques lancées par le cron de chaque minute (app/schedule.php).
 * - « every » : toutes les N secondes (première exécution immédiate) ;
 * - « at » : une fois par jour à partir de HH:MM, heure du Cameroun (rattrapée si le cron a manqué l'heure).
 *   À la première rencontre, une tâche quotidienne attend le lendemain.
 */
final class Scheduler
{
    public function __construct(private PDO $pdo, private Clock $clock)
    {
    }

    /**
     * @param list<array{name: string, every?: int, at?: string, run: callable(): mixed}> $tasks
     * @return list<string> tâches exécutées
     */
    public function run(array $tasks): array
    {
        $now = $this->clock->stamp();
        $ran = [];
        foreach ($tasks as $task) {
            $last = $this->lastRun($task['name']);
            if (!$this->due($task, $last, $now)) {
                if ($last === null) {
                    $this->record($task['name'], $now, null, false);
                }
                continue;
            }
            $error = null;
            try {
                ($task['run'])();
                $ran[] = $task['name'];
            } catch (Throwable $e) {
                $error = $e::class . ': ' . $e->getMessage();
                error_log("Tâche {$task['name']} : $error");
            }
            $this->record($task['name'], $now, $error, $last !== null);
        }

        return $ran;
    }

    /** @param array{every?: int, at?: string} $task */
    private function due(array $task, ?string $last, string $now): bool
    {
        if (isset($task['every'])) {
            return $last === null || strtotime($now . ' UTC') - strtotime($last . ' UTC') >= $task['every'];
        }
        if ($last === null) {
            return false;
        }
        $today = Time::local($now, 'Y-m-d');

        return Time::local($now, 'H:i') >= $task['at'] && Time::local($last, 'Y-m-d') < $today
            || (Time::local($last, 'Y-m-d') === $today && Time::local($last, 'H:i') < $task['at'] && Time::local($now, 'H:i') >= $task['at']);
    }

    private function lastRun(string $name): ?string
    {
        $stmt = $this->pdo->prepare('SELECT last_run_at FROM scheduled_runs WHERE name = ?');
        $stmt->execute([$name]);
        $value = $stmt->fetchColumn();

        return $value === false ? null : (string) $value;
    }

    private function record(string $name, string $at, ?string $error, bool $exists): void
    {
        if ($exists) {
            $this->pdo->prepare('UPDATE scheduled_runs SET last_run_at = ?, last_error = ? WHERE name = ?')->execute([$at, $error, $name]);
        } else {
            $this->pdo->prepare('INSERT INTO scheduled_runs (name, last_run_at, last_error) VALUES (?, ?, ?)')->execute([$name, $at, $error]);
        }
    }
}
