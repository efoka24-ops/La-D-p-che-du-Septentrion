<?php

declare(strict_types=1);

namespace App\Public\Metrics;

use App\Common\Clock;
use PDO;

/**
 * Statistiques d'audience de la rédaction (T101, US15) lues sur les agrégats de T054 : page_views_daily pour les
 * jours déjà agrégés, page_views_hourly au-delà du dernier jour agrégé (l'agrégat de nuit garde 48 h d'heures,
 * qu'il ne faut pas compter deux fois). Aucune donnée personnelle : seulement des comptes par article.
 * Les jours sont ceux de l'agrégat, en UTC (une heure d'écart avec le Cameroun, entre 23 h et minuit).
 */
final class AudienceReport
{
    public const PERIODS = [7, 30];
    public const SOURCES = ['direct', 'search', 'social', 'newsletter', 'other'];
    public const SOURCE_LABELS = ['direct' => 'Accès direct', 'search' => 'Moteurs de recherche', 'social' => 'Réseaux sociaux', 'newsletter' => 'Lettres', 'other' => 'Autres sites'];
    private const TOP = 20;

    public function __construct(private PDO $pdo, private Clock $clock, private ?ConversionSource $conversion = null)
    {
    }

    /** @return array{0: string, 1: string} premier et dernier jour de la période */
    public function period(int $days): array
    {
        $days = in_array($days, self::PERIODS, true) ? $days : self::PERIODS[0];
        $to = $this->clock->now()->format('Y-m-d');

        return [$this->clock->now()->modify('-' . ($days - 1) . ' days')->format('Y-m-d'), $to];
    }

    /** @return array<string, mixed> */
    public function build(int $days, ?int $section = null, ?int $article = null): array
    {
        [$from, $to] = $this->period($days);
        [$sql, $params] = $this->views($from, $to, $section, $article);

        $totals = $this->pdo->prepare("SELECT COALESCE(SUM(v.views), 0) AS views, COALESCE(SUM(v.completes), 0) AS completes,
            COALESCE(SUM(CASE WHEN v.mobile = 1 THEN v.views ELSE 0 END), 0) AS mobile FROM ($sql) v");
        $totals->execute($params);
        $t = array_map('intval', $totals->fetch());

        $byDay = $this->pdo->prepare("SELECT v.day, SUM(v.views) AS views, SUM(v.completes) AS completes FROM ($sql) v GROUP BY v.day");
        $byDay->execute($params);
        $known = [];
        foreach ($byDay->fetchAll() as $r) {
            $known[$r['day']] = ['views' => (int) $r['views'], 'completes' => (int) $r['completes']];
        }
        $series = [];
        for ($d = $from; $d <= $to; $d = gmdate('Y-m-d', strtotime("$d +1 day UTC"))) {
            $series[] = ['day' => $d] + ($known[$d] ?? ['views' => 0, 'completes' => 0]);
        }

        $bySource = $this->pdo->prepare("SELECT v.source, SUM(v.views) AS views FROM ($sql) v GROUP BY v.source");
        $bySource->execute($params);
        $sourceViews = array_map('intval', array_column($bySource->fetchAll(), 'views', 'source'));
        $sources = array_map(fn ($s) => ['source' => $s, 'label' => self::SOURCE_LABELS[$s], 'views' => $sourceViews[$s] ?? 0, 'share' => self::percent($sourceViews[$s] ?? 0, $t['views'])], self::SOURCES);

        // Classements : articles publiés seulement (constitution III), titre français
        $top = $this->pdo->prepare(
            "SELECT a.id, t.title, s.name_fr AS section, SUM(v.views) AS views, SUM(v.completes) AS completes
             FROM ($sql) v JOIN articles a ON a.id = v.article_id
             JOIN article_translations t ON t.article_id = a.id AND t.lang = 'fr'
             JOIN sections s ON s.id = a.section_id
             WHERE a.status = 'publie'
             GROUP BY a.id, t.title, s.name_fr ORDER BY views DESC, a.id LIMIT " . self::TOP
        );
        $top->execute($params);
        $articles = array_map(fn ($r) => ['id' => (int) $r['id'], 'title' => (string) $r['title'], 'section' => (string) $r['section'],
            'views' => (int) $r['views'], 'completes' => (int) $r['completes'], 'completion_rate' => self::percent((int) $r['completes'], (int) $r['views'])], $top->fetchAll());

        $sections = $this->pdo->prepare(
            "SELECT COALESCE(p.id, s.id) AS id, COALESCE(p.name_fr, s.name_fr) AS name, SUM(v.views) AS views, SUM(v.completes) AS completes
             FROM ($sql) v JOIN articles a ON a.id = v.article_id JOIN sections s ON s.id = a.section_id LEFT JOIN sections p ON p.id = s.parent_id
             WHERE a.status = 'publie'
             GROUP BY COALESCE(p.id, s.id), COALESCE(p.name_fr, s.name_fr) ORDER BY views DESC"
        );
        $sections->execute($params);
        $bySection = array_map(fn ($r) => ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'views' => (int) $r['views'], 'share' => self::percent((int) $r['views'], $t['views'])], $sections->fetchAll());

        $conversion = null;
        if ($this->conversion !== null) {
            $c = $this->conversion->conversions($from, $to, $section, $article);
            $conversion = $c + ['rate' => $c['paywall_views'] > 0 ? round($c['subscriptions'] * 100 / $c['paywall_views'], 1) : 0.0];
        }

        return [
            'from' => $from,
            'to' => $to,
            'days_count' => count($series),
            'totals' => [
                'views' => $t['views'],
                'completes' => $t['completes'],
                'completion_rate' => self::percent($t['completes'], $t['views']),
                'mobile_share' => self::percent($t['mobile'], $t['views']),
            ],
            'days' => $series,
            'sources' => $sources,
            'articles' => $articles,
            'sections' => $bySection,
            'conversion' => $conversion,
        ];
    }

    /**
     * Lignes jour par jour et par article pour l'export CSV.
     *
     * @return list<array<string, mixed>>
     */
    public function rows(int $days, ?int $section = null, ?int $article = null): array
    {
        [$from, $to] = $this->period($days);
        [$sql, $params] = $this->views($from, $to, $section, $article);
        $stmt = $this->pdo->prepare(
            "SELECT v.day, a.id, t.title, s.name_fr AS section, SUM(v.views) AS views, SUM(v.completes) AS completes,
                    SUM(CASE WHEN v.mobile = 1 THEN v.views ELSE 0 END) AS mobile
             FROM ($sql) v JOIN articles a ON a.id = v.article_id
             JOIN article_translations t ON t.article_id = a.id AND t.lang = 'fr' JOIN sections s ON s.id = a.section_id
             WHERE a.status = 'publie'
             GROUP BY v.day, a.id, t.title, s.name_fr ORDER BY v.day, views DESC, a.id"
        );
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    /**
     * Sous-requête des lectures de la période : jours agrégés, puis heures postérieures au dernier jour agrégé.
     *
     * @return array{0: string, 1: list<mixed>}
     */
    private function views(string $from, string $to, ?int $section, ?int $article): array
    {
        $last = $this->pdo->query('SELECT MAX(day) FROM page_views_daily')->fetchColumn();
        $hoursFrom = max($from, $last ? gmdate('Y-m-d', strtotime("$last +1 day UTC")) : $from) . ' 00:00:00';
        $hoursTo = gmdate('Y-m-d', strtotime("$to +1 day UTC")) . ' 00:00:00';

        $filter = '';
        $filterParams = [];
        if ($article !== null) {
            $filter = ' AND article_id = ?';
            $filterParams = [$article];
        } elseif ($section !== null) {
            $filter = ' AND article_id IN (SELECT a.id FROM articles a JOIN sections s ON s.id = a.section_id WHERE s.id = ? OR s.parent_id = ?)';
            $filterParams = [$section, $section];
        }

        $sql = "SELECT article_id, day, source, mobile, views, completes FROM page_views_daily WHERE day >= ? AND day <= ?$filter
                UNION ALL
                SELECT article_id, SUBSTR(hour, 1, 10) AS day, source, mobile, views, completes FROM page_views_hourly WHERE hour >= ? AND hour < ?$filter";

        return [$sql, [$from, $to, ...$filterParams, $hoursFrom, $hoursTo, ...$filterParams]];
    }

    private static function percent(int $part, int $whole): int
    {
        return $whole > 0 ? (int) round($part * 100 / $whole) : 0;
    }
}
