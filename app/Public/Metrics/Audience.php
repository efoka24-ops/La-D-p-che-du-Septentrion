<?php

declare(strict_types=1);

namespace App\Public\Metrics;

use App\Common\Clock;
use App\Public\Listings;
use PDO;

/**
 * Import des fichiers de mesure (toutes les 5 min), « Les plus lus » sur 24 h glissantes
 * (toutes les 15 min) et agrégat de nuit vers page_views_daily (T054, plan point 12).
 */
final class Audience
{
    public const MOST_READ = 5;
    private const KEEP_HOURS = 48;

    /** @var list<callable(): void> */
    private array $listeners = [];

    public function __construct(private PDO $pdo, private Clock $clock, private Listings $listings, private string $dir)
    {
    }

    /** Appelé quand la liste des plus lus change (l'accueil se régénère). */
    public function onMostReadChange(callable $listener): void
    {
        $this->listeners[] = $listener;
    }

    /** Importe les lignes nouvelles de chaque fichier ; renvoie le nombre de lignes lues. */
    public function import(): int
    {
        $files = glob($this->dir . '/[0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9].log') ?: [];
        sort($files);
        $total = 0;
        foreach ($files as $file) {
            $total += $this->importFile($file);
        }

        return $total;
    }

    public function refreshMostRead(): bool
    {
        $since = $this->clock->now()->modify('-24 hours')->format('Y-m-d H:00:00');
        $stmt = $this->pdo->prepare(
            "SELECT h.article_id, SUM(h.views) AS views FROM page_views_hourly h JOIN articles a ON a.id = h.article_id
             WHERE h.hour >= ? AND a.status = 'publie' AND a.origin = 'natif' GROUP BY h.article_id HAVING SUM(h.views) > 0
             ORDER BY views DESC, h.article_id LIMIT " . self::MOST_READ
        );
        $stmt->execute([$since]);
        $rows = $stmt->fetchAll();
        $before = array_map('intval', $this->pdo->query('SELECT article_id FROM most_read ORDER BY position')->fetchAll(PDO::FETCH_COLUMN));
        $after = array_map(fn ($r) => (int) $r['article_id'], $rows);

        $now = $this->clock->stamp();
        $this->pdo->beginTransaction();
        $this->pdo->exec('DELETE FROM most_read');
        $insert = $this->pdo->prepare('INSERT INTO most_read (position, article_id, views, computed_at) VALUES (?, ?, ?, ?)');
        foreach ($rows as $i => $r) {
            $insert->execute([$i + 1, $r['article_id'], $r['views'], $now]);
        }
        $this->pdo->commit();
        if ($before === $after) {
            return false;
        }
        foreach ($this->listeners as $listener) {
            $listener();
        }

        return true;
    }

    /** @return list<array<string, mixed>> */
    public function mostRead(string $lang): array
    {
        return array_map(
            fn ($r) => ['id' => (int) $r['id']] + $r,
            $this->listings->cards($lang, 'JOIN most_read mr ON mr.article_id = a.id', '1 = 1', [], 'mr.position', self::MOST_READ),
        );
    }

    /** Chaque nuit : jours complets vers page_views_daily, puis heures et fichiers de plus de 48 h retirés. */
    public function nightly(): void
    {
        $this->import();
        $today = $this->clock->now()->format('Y-m-d');
        $cutoff = $this->clock->now()->modify('-' . self::KEEP_HOURS . ' hours')->format('Y-m-d H:00:00');
        $days = $this->pdo->prepare('SELECT DISTINCT SUBSTR(hour, 1, 10) FROM page_views_hourly WHERE hour < ?');
        $days->execute([$today . ' 00:00:00']);
        foreach ($days->fetchAll(PDO::FETCH_COLUMN) as $day) {
            $done = $this->pdo->prepare('SELECT 1 FROM page_views_daily WHERE day = ? LIMIT 1');
            $done->execute([$day]);
            if ($done->fetchColumn()) {
                continue; // déjà agrégé : les heures restantes de ce jour ne sont plus complètes
            }
            $this->pdo->prepare(
                'INSERT INTO page_views_daily (article_id, day, source, mobile, views, completes)
                 SELECT article_id, ?, source, mobile, SUM(views), SUM(completes) FROM page_views_hourly
                 WHERE hour >= ? AND hour <= ? GROUP BY article_id, source, mobile'
            )->execute([$day, "$day 00:00:00", "$day 23:00:00"]);
        }
        $this->pdo->prepare('DELETE FROM page_views_hourly WHERE hour < ?')->execute([$cutoff]);

        $oldest = gmdate('YmdH', strtotime($cutoff . ' UTC'));
        foreach (glob($this->dir . '/*.log') ?: [] as $file) {
            $name = basename($file, '.log');
            if ($name < $oldest && $this->offset(basename($file)) >= (int) filesize($file)) {
                @unlink($file);
                $this->pdo->prepare('DELETE FROM metrics_files WHERE name = ?')->execute([basename($file)]);
            }
        }
    }

    private function importFile(string $file): int
    {
        $name = basename($file);
        $offset = $this->offset($name);
        $size = (int) filesize($file);
        if ($size <= $offset) {
            return 0;
        }
        $handle = fopen($file, 'rb');
        if ($handle === false) {
            return 0;
        }
        fseek($handle, $offset);
        $chunk = (string) fread($handle, $size - $offset);
        fclose($handle);
        $end = strrpos($chunk, "\n");
        if ($end === false) {
            return 0; // ligne en cours d'écriture
        }
        $chunk = substr($chunk, 0, $end + 1);

        $counts = [];
        $lines = 0;
        foreach (explode("\n", rtrim($chunk, "\n")) as $line) {
            $parts = explode("\t", $line);
            if (count($parts) !== 5 || !ctype_digit($parts[0]) || !ctype_digit($parts[1]) || !in_array($parts[2], ['v', 'c'], true)) {
                continue;
            }
            $lines++;
            $key = implode('|', [(int) $parts[1], gmdate('Y-m-d H:00:00', (int) $parts[0]), in_array($parts[3], Beacon::SOURCES, true) ? $parts[3] : 'other', $parts[4] === '1' ? 1 : 0]);
            $counts[$key] ??= [0, 0];
            $counts[$key][$parts[2] === 'v' ? 0 : 1]++;
        }

        $this->pdo->beginTransaction();
        try {
            $exists = $this->pdo->prepare('SELECT 1 FROM articles WHERE id = ?');
            $select = $this->pdo->prepare('SELECT 1 FROM page_views_hourly WHERE article_id = ? AND hour = ? AND source = ? AND mobile = ?');
            $update = $this->pdo->prepare('UPDATE page_views_hourly SET views = views + ?, completes = completes + ? WHERE article_id = ? AND hour = ? AND source = ? AND mobile = ?');
            $insert = $this->pdo->prepare('INSERT INTO page_views_hourly (article_id, hour, source, mobile, views, completes) VALUES (?, ?, ?, ?, ?, ?)');
            foreach ($counts as $key => [$views, $completes]) {
                [$article, $hour, $source, $mobile] = explode('|', $key);
                $exists->execute([$article]);
                if (!$exists->fetchColumn()) {
                    continue;
                }
                $select->execute([$article, $hour, $source, $mobile]);
                if ($select->fetchColumn()) {
                    $update->execute([$views, $completes, $article, $hour, $source, $mobile]);
                } else {
                    $insert->execute([$article, $hour, $source, $mobile, $views, $completes]);
                }
            }
            $newOffset = $offset + strlen($chunk);
            $this->pdo->prepare('DELETE FROM metrics_files WHERE name = ?')->execute([$name]);
            $this->pdo->prepare('INSERT INTO metrics_files (name, read_offset, updated_at) VALUES (?, ?, ?)')->execute([$name, $newOffset, $this->clock->stamp()]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        return $lines;
    }

    private function offset(string $name): int
    {
        $stmt = $this->pdo->prepare('SELECT read_offset FROM metrics_files WHERE name = ?');
        $stmt->execute([$name]);

        return (int) $stmt->fetchColumn();
    }
}
