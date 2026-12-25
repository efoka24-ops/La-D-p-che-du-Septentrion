<?php

declare(strict_types=1);

namespace App\Common\Jobs;

use App\Common\Clock;
use PDO;

/**
 * File de tâches en base (table `jobs`), vidée par le cron chaque minute.
 * Elle remplace la ligne de commande sur un hébergement mutualisé sans SSH :
 * les tâches longues (import de reprise, envois) y sont découpées en petits paquets.
 */
final class Queue
{
    /** Délai après lequel une tâche réservée mais jamais terminée est rendue à la file. */
    private const STALE_RESERVATION = '-10 minutes';

    public function __construct(private PDO $pdo, private Clock $clock)
    {
    }

    /** @param array<string, mixed> $payload */
    public function push(string $handler, array $payload = [], string $queue = 'default', ?string $delay = null, int $maxAttempts = 5): int
    {
        $available = $delay ? $this->clock->now()->modify($delay) : $this->clock->now();
        $stmt = $this->pdo->prepare(
            'INSERT INTO jobs (queue, handler, payload, attempts, max_attempts, available_at, created_at)
             VALUES (?, ?, ?, 0, ?, ?, ?)'
        );
        $stmt->execute([
            $queue,
            $handler,
            json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            $maxAttempts,
            $this->clock->stamp($available),
            $this->clock->stamp(),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Réserve la prochaine tâche due. La réservation passe par une mise à jour conditionnelle,
     * pour que deux crons qui se chevauchent ne prennent pas la même tâche.
     *
     * @return array{id:int, handler:string, payload:array<string,mixed>, attempts:int, max_attempts:int}|null
     */
    public function reserve(string $queue = 'default'): ?array
    {
        $now = $this->clock->stamp();
        $stale = $this->clock->stamp($this->clock->now()->modify(self::STALE_RESERVATION));
        for ($try = 0; $try < 5; $try++) {
            $stmt = $this->pdo->prepare(
                'SELECT id, handler, payload, attempts, max_attempts FROM jobs
                 WHERE queue = ? AND done_at IS NULL AND failed_at IS NULL AND available_at <= ?
                   AND (reserved_at IS NULL OR reserved_at < ?)
                 ORDER BY available_at, id LIMIT 1'
            );
            $stmt->execute([$queue, $now, $stale]);
            $row = $stmt->fetch();
            if (!$row) {
                return null;
            }
            $claim = $this->pdo->prepare(
                'UPDATE jobs SET reserved_at = ?, attempts = attempts + 1
                 WHERE id = ? AND done_at IS NULL AND (reserved_at IS NULL OR reserved_at < ?)'
            );
            $claim->execute([$now, $row['id'], $stale]);
            if ($claim->rowCount() === 1) {
                return [
                    'id' => (int) $row['id'],
                    'handler' => (string) $row['handler'],
                    'payload' => json_decode((string) $row['payload'], true) ?: [],
                    'attempts' => (int) $row['attempts'] + 1,
                    'max_attempts' => (int) $row['max_attempts'],
                ];
            }
        }

        return null;
    }

    public function complete(int $id): void
    {
        $this->pdo->prepare('UPDATE jobs SET done_at = ?, reserved_at = NULL WHERE id = ?')
            ->execute([$this->clock->stamp(), $id]);
    }

    /** Échec d'un essai : nouvel essai plus tard (1, 2, 4… minutes) ou abandon définitif. */
    public function fail(int $id, int $attempts, int $maxAttempts, string $error): void
    {
        if ($attempts >= $maxAttempts) {
            $this->pdo->prepare('UPDATE jobs SET failed_at = ?, reserved_at = NULL, last_error = ? WHERE id = ?')
                ->execute([$this->clock->stamp(), mb_substr($error, 0, 2000), $id]);

            return;
        }
        $retry = $this->clock->now()->modify('+' . (2 ** ($attempts - 1)) . ' minutes');
        $this->pdo->prepare('UPDATE jobs SET available_at = ?, reserved_at = NULL, last_error = ? WHERE id = ?')
            ->execute([$this->clock->stamp($retry), mb_substr($error, 0, 2000), $id]);
    }

    public function pending(string $queue = 'default'): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM jobs WHERE queue = ? AND done_at IS NULL AND failed_at IS NULL');
        $stmt->execute([$queue]);

        return (int) $stmt->fetchColumn();
    }
}
