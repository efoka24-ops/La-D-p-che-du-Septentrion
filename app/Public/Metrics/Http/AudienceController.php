<?php

declare(strict_types=1);

namespace App\Public\Metrics\Http;

use App\Common\Features;
use App\Common\Http\BackOfficeView;
use App\Public\Metrics\AudienceReport;
use PDO;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpNotFoundException;

/** Écran « Audience » du back-office (T101, US15), livré avec la V3 : masqué (404) avant. */
final class AudienceController
{
    public function __construct(private BackOfficeView $view, private AudienceReport $report, private Features $features, private PDO $pdo)
    {
    }

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        [$days, $section, $article] = $this->filters($request);
        $report = $this->report->build($days, $section, $article);
        $max = max(1, ...array_column($report['days'], 'views'));
        $width = 100 / max(1, count($report['days']));
        $report['chart'] = array_map(fn ($d, $i) => $d + [
            'x' => round($i * $width, 3),
            'w' => round($width * 0.8, 3),
            'h' => round($d['views'] * 100 / $max, 2),
            'hc' => round($d['completes'] * 100 / $max, 2),
        ], $report['days'], array_keys($report['days']));
        $report['chart_max'] = $max;

        return $this->view->render($request, $response->withHeader('Cache-Control', 'no-store'), 'redaction/audience.twig', [
            'r' => $report,
            'days' => $days,
            'section' => $section,
            'article' => $article,
            'article_title' => $article ? $this->title($article) : null,
            'sections' => $this->pdo->query('SELECT id, name_fr FROM sections WHERE parent_id IS NULL ORDER BY menu_order, id')->fetchAll(),
            'periods' => AudienceReport::PERIODS,
            'query' => http_build_query(array_filter(['periode' => $days, 'rubrique' => $section, 'article' => $article])),
        ]);
    }

    public function export(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        [$days, $section, $article] = $this->filters($request);
        [$from, $to] = $this->report->period($days);
        $out = fopen('php://temp', 'w+');
        fwrite($out, "\u{FEFF}"); // tableurs : UTF-8
        fputcsv($out, ['jour', 'article', 'titre', 'rubrique', 'lectures', 'lectures_completes', 'lectures_mobiles'], ';');
        foreach ($this->report->rows($days, $section, $article) as $r) {
            fputcsv($out, [$r['day'], $r['id'], self::cell((string) $r['title']), $r['section'], $r['views'], $r['completes'], $r['mobile']], ';');
        }
        rewind($out);
        $response->getBody()->write((string) stream_get_contents($out));

        return $response->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', "attachment; filename=\"audience-$from-$to.csv\"")
            ->withHeader('Cache-Control', 'no-store');
    }

    /** @return array{0: int, 1: ?int, 2: ?int} */
    private function filters(ServerRequestInterface $request): array
    {
        if (!$this->features->enabled(Features::V3)) {
            throw new HttpNotFoundException($request);
        }
        $q = $request->getQueryParams();
        $days = (int) ($q['periode'] ?? 7);
        $section = ctype_digit((string) ($q['rubrique'] ?? '')) ? (int) $q['rubrique'] : null;
        $article = ctype_digit((string) ($q['article'] ?? '')) ? (int) $q['article'] : null;
        if ($article !== null && $this->title($article) === null) {
            $article = null; // article inconnu ou non publié : pas de filtre, aucun titre non publié montré
        }

        return [in_array($days, AudienceReport::PERIODS, true) ? $days : 7, $section, $article];
    }

    private function title(int $article): ?string
    {
        $stmt = $this->pdo->prepare("SELECT t.title FROM articles a JOIN article_translations t ON t.article_id = a.id AND t.lang = 'fr' WHERE a.id = ? AND a.status = 'publie'");
        $stmt->execute([$article]);
        $title = $stmt->fetchColumn();

        return $title === false ? null : (string) $title;
    }

    /** Neutralise les formules de tableur (=, +, -, @) dans une cellule texte. */
    private static function cell(string $text): string
    {
        return preg_match('/^[=+\-@\t\r]/', $text) ? "'" . $text : $text;
    }
}
