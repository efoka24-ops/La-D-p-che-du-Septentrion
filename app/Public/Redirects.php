<?php

declare(strict_types=1);

namespace App\Public;

use App\Common\Clock;
use PDO;

/**
 * Redirections permanentes (FR-008, data-model règle 2) : une adresse publiée reste valable.
 * Les chaînes sont aplaties : une ancienne adresse mène toujours en un saut à l'adresse actuelle.
 */
final class Redirects
{
    public function __construct(private PDO $pdo, private Clock $clock)
    {
    }

    public function add(string $old, string $new, int $code = 301): void
    {
        $old = self::normalise($old);
        $new = self::normalise($new);
        if ($old === $new || $old === '' || $new === '') {
            return;
        }
        // La nouvelle adresse redevient valable : elle ne redirige plus
        $this->pdo->prepare('DELETE FROM redirects WHERE old_path = ?')->execute([$new]);
        // Aplatir : tout ce qui menait à l'ancienne adresse mène à la nouvelle
        $this->pdo->prepare('UPDATE redirects SET new_path = ? WHERE new_path = ?')->execute([$new, $old]);
        $this->pdo->prepare('DELETE FROM redirects WHERE old_path = new_path')->execute();
        $exists = $this->pdo->prepare('SELECT id FROM redirects WHERE old_path = ?');
        $exists->execute([$old]);
        if ($exists->fetchColumn()) {
            $this->pdo->prepare('UPDATE redirects SET new_path = ?, code = ? WHERE old_path = ?')->execute([$new, $code, $old]);
        } else {
            $this->pdo->prepare('INSERT INTO redirects (old_path, new_path, code, created_at) VALUES (?, ?, ?, ?)')->execute([$old, $new, $code, $this->clock->stamp()]);
        }
    }

    /**
     * Ajoute les redirections entre deux états d'un ensemble d'adresses (clé => adresse).
     *
     * @param array<string, string> $before
     * @param array<string, string> $after
     */
    public function track(array $before, array $after): int
    {
        $n = 0;
        foreach ($before as $key => $old) {
            if (isset($after[$key]) && $after[$key] !== $old) {
                $this->add($old, $after[$key]);
                $n++;
            }
        }

        return $n;
    }

    public function find(string $path): ?string
    {
        $stmt = $this->pdo->prepare('SELECT new_path FROM redirects WHERE old_path = ?');
        $stmt->execute([self::normalise($path)]);
        $found = $stmt->fetchColumn();

        return $found === false ? null : (string) $found;
    }

    private static function normalise(string $path): string
    {
        $path = '/' . ltrim(trim($path), '/');

        return $path === '/' || $path === '/en/' ? $path : rtrim($path, '/');
    }
}
