<?php

declare(strict_types=1);

namespace App\Ads;

use App\Common\Clock;
use App\Common\Time;
use PDO;

/**
 * Affichages et clics par jour (T065). La balise (public/m.php) écrit storage/metrics/pub-AAAAMMJJHH.log ;
 * le cron lit ces fichiers par morceaux, une seule fois, et cumule par campagne et par jour au Cameroun.
 */
final class AdStats
{
    private const KEEP_HOURS = 48;

    public function __construct(private PDO $pdo, private Clock $clock, private string $dir)
    {
    }

    /** @return int nombre d'événements comptés */
    public function import(): int
    {
        $total = 0;
        $files = glob($this->dir . '/pub-[0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9].log') ?: [];
        sort($files);
        foreach ($files as $file) {
            $total += $this->importFile($file);
        }
        $this->cleanup($files);

        return $total;
    }

    /** @return list<array{day: string, impressions: int, clicks: int}> les jours les plus récents d'abord */
    public function daily(int $campaignId): array
    {
        $stmt = $this->pdo->prepare('SELECT day, impressions, clicks FROM ad_stats WHERE campaign_id = ? ORDER BY day DESC');
        $stmt->execute([$campaignId]);

        return array_map(fn ($r) => ['day' => (string) $r['day'], 'impressions' => (int) $r['impressions'], 'clicks' => (int) $r['clicks']], $stmt->fetchAll());
    }

    /** @return array<int, array{impressions: int, clicks: int}> cumul par campagne */
    public function totals(): array
    {
        $out = [];
        foreach ($this->pdo->query('SELECT campaign_id, SUM(impressions) AS i, SUM(clicks) AS k FROM ad_stats GROUP BY campaign_id')->fetchAll() as $r) {
            $out[(int) $r['campaign_id']] = ['impressions' => (int) $r['i'], 'clicks' => (int) $r['k']];
        }

        return $out;
    }

    /** Taux de clic affiché : « 25,0 % », ou « — » sans affichage. */
    public static function rate(int $impressions, int $clicks): string
    {
        return $impressions > 0 ? number_format($clicks / $impressions * 100, 1, ',', ' ') . ' %' : '—';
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
        foreach (explode("\n", rtrim($chunk, "\n")) as $line) {
            $parts = explode("\t", $line);
            if (count($parts) !== 3 || !ctype_digit($parts[0]) || !ctype_digit($parts[1]) || !in_array($parts[2], ['i', 'k'], true)) {
                continue;
            }
            $key = (int) $parts[1] . '|' . Time::local(gmdate('Y-m-d H:i:s', (int) $parts[0]), 'Y-m-d');
            $counts[$key] ??= [0, 0];
            $counts[$key][$parts[2] === 'i' ? 0 : 1]++;
        }

        $lines = 0;
        $this->pdo->beginTransaction();
        try {
            $exists = $this->pdo->prepare('SELECT 1 FROM campaigns WHERE id = ?');
            $select = $this->pdo->prepare('SELECT 1 FROM ad_stats WHERE campaign_id = ? AND day = ?');
            $update = $this->pdo->prepare('UPDATE ad_stats SET impressions = impressions + ?, clicks = clicks + ? WHERE campaign_id = ? AND day = ?');
            $insert = $this->pdo->prepare('INSERT INTO ad_stats (campaign_id, day, impressions, clicks) VALUES (?, ?, ?, ?)');
            foreach ($counts as $key => [$impressions, $clicks]) {
                [$campaign, $day] = explode('|', $key);
                $exists->execute([$campaign]);
                if (!$exists->fetchColumn()) {
                    continue;
                }
                $lines += $impressions + $clicks;
                $select->execute([$campaign, $day]);
                if ($select->fetchColumn()) {
                    $update->execute([$impressions, $clicks, $campaign, $day]);
                } else {
                    $insert->execute([$campaign, $day, $impressions, $clicks]);
                }
            }
            $this->pdo->prepare('DELETE FROM metrics_files WHERE name = ?')->execute([$name]);
            $this->pdo->prepare('INSERT INTO metrics_files (name, read_offset, updated_at) VALUES (?, ?, ?)')->execute([$name, $offset + strlen($chunk), $this->clock->stamp()]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        return $lines;
    }

    /** @param list<string> $files */
    private function cleanup(array $files): void
    {
        $oldest = $this->clock->now()->modify('-' . self::KEEP_HOURS . ' hours')->format('YmdH');
        foreach ($files as $file) {
            $name = basename($file);
            if (substr($name, 4, 10) < $oldest && $this->offset($name) >= (int) filesize($file)) {
                @unlink($file);
                $this->pdo->prepare('DELETE FROM metrics_files WHERE name = ?')->execute([$name]);
            }
        }
    }

    private function offset(string $name): int
    {
        $stmt = $this->pdo->prepare('SELECT read_offset FROM metrics_files WHERE name = ?');
        $stmt->execute([$name]);

        return (int) $stmt->fetchColumn();
    }
}
