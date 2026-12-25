<?php

declare(strict_types=1);

namespace App\Integrations\Pdf;

use App\Common\Clock;
use App\Common\Time;
use App\Newsroom\Blocks\BlockRenderer;
use App\Newsroom\Blocks\Cleaned;
use PDO;

/**
 * Édition PDF du jour (US12, scénario 10, FR-019, SC-010), produite à 6 h dans chaque langue : la une,
 * les articles de la veille par rubrique, l'éditorial puis les brèves en dernières pages ; 40 pages au plus
 * (articles longs coupés avec renvoi vers le site). Fichiers hors de la racine web, servis aux formules qui l'incluent.
 */
final class DailyEdition
{
    public const MAX_PAGES = 40;
    private const ARTICLE_BUDGET = 35; // pages au-delà desquelles on n'ajoute plus d'article (éditorial et brèves gardent leur place)
    private const ARTICLE_CHARS = 6000;
    private const FRONT_MAX = 5;
    private const DAYS_FR = ['dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];
    private const MONTHS_FR = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

    public function __construct(
        private PDO $pdo,
        private Clock $clock,
        private BlockRenderer $renderer,
        private string $dir,
        private bool $compress,
        private string $appUrl,
    ) {
    }

    /**
     * Produit (ou reproduit) l'édition d'un jour (jour au Cameroun, Y-m-d) ; les articles sont ceux de la veille.
     *
     * @return array{status: string, pages: int, file: ?string}
     */
    public function produce(string $day, string $lang): array
    {
        $lang = $lang === 'en' ? 'en' : 'fr';
        $en = $lang === 'en';
        $from = (string) Time::toUtc((new \DateTimeImmutable($day))->modify('-1 day')->format('Y-m-d') . ' 00:00:00');
        $to = (string) Time::toUtc($day . ' 00:00:00');

        $articles = $this->articles($lang, $from, $to);
        $briefs = $this->briefs($lang, $from, $to);
        if ($articles === [] && $briefs === []) {
            return $this->save($day, $lang, 'vide', null, 0, []);
        }
        $editorials = array_values(array_filter($articles, fn ($a) => self::isEditorial((string) $a['kicker'])));
        $others = array_values(array_filter($articles, fn ($a) => !self::isEditorial((string) $a['kicker'])));
        $host = (string) (parse_url($this->appUrl, PHP_URL_HOST) ?: $this->appUrl);
        $more = $en ? "Read more on $host" : "Lire la suite sur $host";

        $pdf = new PdfWriter(self::MAX_PAGES, $this->compress, 'La Dépêche du Septentrion - ' . $this->dateLabel($day, $lang) . ' - ' . $host);
        $pdf->addPage();
        $pdf->text('La Dépêche du Septentrion', 30, 'title', 1.2, 4);
        $pdf->text($en ? 'The daily news of Northern Cameroon' : 'Le quotidien de l’actualité du Grand Nord', 10, 'italic', 1.4, 2);
        $pdf->text(($en ? 'Edition of ' : 'Édition du ') . $this->dateLabel($day, $lang), 11, 'bold', 1.4, 2);
        $pdf->rule(14);

        $included = [];
        $front = $this->front($lang);
        if ($front !== []) {
            $pdf->text($en ? 'FRONT PAGE' : 'À LA UNE', 12, 'bold', 1.4, 8);
            foreach ($front as $f) {
                $pdf->text((string) $f['title'], 15, 'title', 1.3, 3);
                $pdf->text((string) $f['lede'], 10.5, 'italic', 1.4, 10);
            }
        }

        $section = null;
        $skipped = 0;
        foreach ($others as $a) {
            if ($pdf->pageCount() >= self::ARTICLE_BUDGET) {
                $skipped++;
                continue;
            }
            if ($a['section'] !== $section) {
                $section = $a['section'];
                $pdf->addPage();
                $pdf->text(mb_strtoupper((string) $section), 13, 'bold', 1.4, 2);
                $pdf->rule(10);
            }
            $this->article($pdf, $a, $more, $lang);
            $included[] = (int) $a['id'];
        }
        if ($skipped > 0) {
            $pdf->text($en ? "$skipped more articles from yesterday on $host" : "$skipped autres articles de la veille à lire sur $host", 10.5, 'italic', 1.4, 8);
        }

        if ($editorials !== [] || $briefs !== []) {
            $pdf->addPage();
        }
        foreach ($editorials as $a) {
            $pdf->text($en ? 'EDITORIAL' : 'ÉDITORIAL', 13, 'bold', 1.4, 2);
            $pdf->rule(10);
            $this->article($pdf, $a, $more, $lang);
            $included[] = (int) $a['id'];
        }
        if ($briefs !== []) {
            $pdf->text($en ? 'IN BRIEF' : 'BRÈVES', 13, 'bold', 1.4, 2);
            $pdf->rule(8);
            foreach ($briefs as $b) {
                $pdf->text((string) $b['text'] . ($b['source'] !== '' ? ' (' . $b['source'] . ')' : ''), 10.5, 'regular', 1.4, 6);
                $included[] = 'b' . $b['id'];
            }
        }

        if (!is_dir($this->dir) && !mkdir($this->dir, 0750, true) && !is_dir($this->dir)) {
            throw new \RuntimeException('Dossier des éditions impossible à créer');
        }
        $file = "$day-$lang.pdf";
        file_put_contents($this->dir . '/' . $file . '.tmp', $pdf->output());
        rename($this->dir . '/' . $file . '.tmp', $this->dir . '/' . $file);

        return $this->save($day, $lang, 'produite', $file, $pdf->pageCount(), $included);
    }

    /** Cron de 6 h : une seule édition par jour et par langue. @return array{status: string, pages: int, file: ?string} */
    public function runToday(string $lang): array
    {
        $day = Time::local($this->clock->stamp(), 'Y-m-d');
        $row = $this->forDay($day, $lang);
        if ($row !== null) {
            return ['status' => (string) $row['status'], 'pages' => (int) $row['pages'], 'file' => $row['file_path']];
        }

        return $this->produce($day, $lang);
    }

    /** @return array<string, mixed>|null */
    public function forDay(string $day, string $lang): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM daily_editions WHERE day = ? AND lang = ?');
        $stmt->execute([$day, $lang]);

        return $stmt->fetch() ?: null;
    }

    /** Dernière édition parue (aujourd'hui ou avant). @return array<string, mixed>|null */
    public function latest(string $lang): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM daily_editions WHERE lang = ? AND day <= ? ORDER BY day DESC LIMIT 1');
        $stmt->execute([$lang, Time::local($this->clock->stamp(), 'Y-m-d')]);

        return $stmt->fetch() ?: null;
    }

    /** Chemin du fichier d'une édition produite, ou null. @param array<string, mixed> $row */
    public function path(array $row): ?string
    {
        if ($row['status'] !== 'produite' || !preg_match('/^\d{4}-\d{2}-\d{2}-(fr|en)\.pdf$/', (string) $row['file_path'])) {
            return null;
        }
        $path = $this->dir . '/' . $row['file_path'];

        return is_file($path) ? $path : null;
    }

    public function dateLabel(string $day, string $lang): string
    {
        $date = new \DateTimeImmutable($day);
        if ($lang === 'en') {
            return $date->format('l, F j, Y');
        }

        return self::DAYS_FR[(int) $date->format('w')] . ' ' . (int) $date->format('j') . ' ' . self::MONTHS_FR[(int) $date->format('n') - 1] . ' ' . $date->format('Y');
    }

    /** @param array<string, mixed> $a */
    private function article(PdfWriter $pdf, array $a, string $more, string $lang): void
    {
        if ($pdf->remaining() < 120) {
            $pdf->addPage();
        }
        if ($a['kicker'] !== '' && !self::isEditorial((string) $a['kicker'])) {
            $pdf->text((string) $a['kicker'], 9, 'italic', 1.4, 1);
        }
        $pdf->text((string) $a['title'], 16, 'title', 1.25, 3);
        $pdf->text(($lang === 'en' ? 'Published ' : 'Publié le ') . Time::local((string) $a['published'], 'd/m/Y H:i'), 8.5, 'italic', 1.4, 4);
        if ($a['lede'] !== '') {
            $pdf->text((string) $a['lede'], 11, 'bold', 1.4, 6);
        }
        // Blocs lus un article à la fois : la mémoire reste faible même avec beaucoup d'articles
        $stmt = $this->pdo->prepare('SELECT blocks FROM article_translations WHERE id = ?');
        $stmt->execute([$a['translation_id']]);
        $text = $this->renderer->plainText(Cleaned::decode($stmt->fetchColumn() ?: null));
        $cut = mb_strlen($text) > self::ARTICLE_CHARS;
        if ($cut) {
            $text = mb_substr($text, 0, self::ARTICLE_CHARS);
            $text = mb_substr($text, 0, (int) mb_strrpos($text, ' ')) . ' […]';
        }
        foreach (explode("\n", $text) as $paragraph) {
            $pdf->text($paragraph, 10.5, 'regular', 1.4, 5);
        }
        if ($cut) {
            $pdf->text($more, 9.5, 'italic', 1.4, 4);
        }
        $pdf->rule(12);
    }

    /** @return list<array<string, mixed>> */
    private function articles(string $lang, string $from, string $to): array
    {
        $name = $lang === 'en' ? 'name_en' : 'name_fr';
        $stmt = $this->pdo->prepare(
            "SELECT a.id, t.id AS translation_id, t.kicker, t.title, t.lede, COALESCE(a.first_published_at, a.published_at) AS published,
                    COALESCE(p.$name, s.$name) AS section, COALESCE(p.menu_order, s.menu_order) AS section_order
             FROM articles a JOIN article_translations t ON t.article_id = a.id AND t.lang = ?
             JOIN sections s ON s.id = a.section_id LEFT JOIN sections p ON p.id = s.parent_id
             WHERE a.status = 'publie' AND t.title <> '' AND COALESCE(a.first_published_at, a.published_at) >= ? AND COALESCE(a.first_published_at, a.published_at) < ?
             ORDER BY section_order, section, published"
        );
        $stmt->execute([$lang, $from, $to]);

        return array_map(fn ($r) => $r + ['kicker' => '', 'lede' => ''], array_map(fn ($r) => array_map(fn ($v) => $v ?? '', $r), $stmt->fetchAll()));
    }

    /** @return list<array<string, mixed>> */
    private function front(string $lang): array
    {
        $now = $this->clock->stamp();
        $stmt = $this->pdo->prepare(
            "SELECT t.title, t.lede FROM front_slots f JOIN articles a ON a.id = f.article_id JOIN article_translations t ON t.article_id = a.id AND t.lang = ?
             WHERE a.status = 'publie' AND t.title <> '' AND (f.show_from IS NULL OR f.show_from <= ?) AND (f.show_until IS NULL OR f.show_until > ?)
             ORDER BY f.position LIMIT " . self::FRONT_MAX
        );
        $stmt->execute([$lang, $now, $now]);

        return array_map(fn ($r) => ['title' => (string) $r['title'], 'lede' => (string) ($r['lede'] ?? '')], $stmt->fetchAll());
    }

    /** @return list<array{id: int, text: string, source: string}> */
    private function briefs(string $lang, string $from, string $to): array
    {
        $column = $lang === 'en' ? 'text_en' : 'text_fr';
        $stmt = $this->pdo->prepare("SELECT id, $column AS text, source FROM briefs WHERE status = 'publie' AND $column <> '' AND published_at >= ? AND published_at < ? ORDER BY published_at");
        $stmt->execute([$from, $to]);

        return array_map(fn ($r) => ['id' => (int) $r['id'], 'text' => (string) $r['text'], 'source' => (string) $r['source']], $stmt->fetchAll());
    }

    /** L'éditorial se reconnaît à son surtitre « Éditorial » / « Editorial ». */
    private static function isEditorial(string $kicker): bool
    {
        $plain = strtolower((string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', trim($kicker)));

        return str_starts_with(preg_replace('/[^a-z]/', '', $plain) ?? '', 'editorial');
    }

    /**
     * @param list<int|string> $included
     * @return array{status: string, pages: int, file: ?string}
     */
    private function save(string $day, string $lang, string $status, ?string $file, int $pages, array $included): array
    {
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('DELETE FROM daily_editions WHERE day = ? AND lang = ?')->execute([$day, $lang]);
            $this->pdo->prepare('INSERT INTO daily_editions (day, lang, status, file_path, pages, articles, produced_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([$day, $lang, $status, $file, $pages, json_encode($included), $this->clock->stamp()]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        return ['status' => $status, 'pages' => $pages, 'file' => $file];
    }
}
