<?php

declare(strict_types=1);

namespace App\Import;

use App\Common\Audit\AuditLog;
use App\Common\Auth\CurrentUser;
use App\Common\Auth\Users;
use App\Common\Clock;
use App\Common\Jobs\Queue;
use App\Common\Text\Slug;
use App\Newsroom\Articles\ArticleRefused;
use App\Newsroom\Articles\Articles;
use App\Newsroom\Articles\Status;
use App\Newsroom\Blocks\BlockCleaner;
use App\Newsroom\Blocks\BlockRenderer;
use App\Newsroom\Blocks\Cleaned;
use App\Newsroom\Blocks\HtmlCleaner;
use App\Newsroom\Media\MediaLibrary;
use App\Newsroom\Taxonomy\Authors;
use App\Newsroom\Taxonomy\Tags;
use App\Newsroom\Workflow;
use App\Public\ArticleUrls;
use App\Public\Redirects;
use PDO;

/**
 * Reprise des contenus existants (US18, FR-025, T068) : lots importés en tâche de fond (file de jobs du cron,
 * paquets de 200, reprise après arrêt), articles « à vérifier » invisibles du public, vérification
 * un par un, mise en ligne par lot des seuls vérifiés par le rédacteur en chef, suivi de l'avancement.
 */
final class Reprise
{
    public const JOB = 'reprise.importer';
    public const PACKET = 200;
    public const FORMATS = ['jsonl' => 'JSON Lines (format d’échange)', 'wxr' => 'Export WordPress (XML)'];
    private const LEDE_MAX = 300;

    public function __construct(
        private PDO $pdo,
        private Clock $clock,
        private AuditLog $audit,
        private Queue $queue,
        private Users $users,
        private Articles $articles,
        private Workflow $workflow,
        private MediaLibrary $media,
        private Tags $tags,
        private Authors $authors,
        private BlockCleaner $cleaner,
        private BlockRenderer $renderer,
        private HtmlCleaner $html,
        private ImageFetcher $fetcher,
        private ArticleUrls $urls,
        private Redirects $redirects,
        private string $importDir,
    ) {
        $this->importDir = rtrim($importDir, '/\\');
    }

    // ---------- Lots ----------

    /**
     * Lance l'import d'un lot (rédacteur en chef) : le fichier est rangé hors de la racine web,
     * le lot est mis dans la file de jobs ; rien n'est importé pendant la requête.
     *
     * @param array{source?: string, default_credit?: string, section_id?: int|string, base_url?: string} $options
     */
    public function launch(CurrentUser $user, string $path, string $clientName, array $options): int
    {
        if (!$user->can('reprise.manage')) {
            throw ArticleRefused::forbidden('Seul le rédacteur en chef lance un import.');
        }
        $format = match (strtolower(pathinfo($clientName, PATHINFO_EXTENSION))) {
            'jsonl', 'ndjson', 'json' => 'jsonl',
            'xml' => 'wxr',
            default => throw ArticleRefused::invalid('Format accepté : JSON Lines (.jsonl) ou export WordPress (.xml).'),
        };
        if (!is_file($path) || filesize($path) === 0) {
            throw ArticleRefused::invalid('Choisissez le fichier du lot à importer.');
        }
        $source = Slug::make((string) ($options['source'] ?? '')) ?: 'ancien-site';
        $source = substr($source, 0, 60);
        $section = (int) ($options['section_id'] ?? 0);
        $exists = $this->pdo->prepare('SELECT 1 FROM sections WHERE id = ?');
        $exists->execute([$section]);
        if (!$exists->fetchColumn()) {
            throw ArticleRefused::invalid('Choisissez la rubrique par défaut du lot.');
        }
        $credit = mb_substr($this->html->text((string) ($options['default_credit'] ?? '')), 0, 200);
        $base = trim((string) ($options['base_url'] ?? ''));
        if ($base !== '' && !preg_match('#^https?://[^\s/]+#i', $base)) {
            throw ArticleRefused::invalid('Adresse de l’ancien site invalide (http ou https).');
        }

        if (!is_dir($this->importDir) && !@mkdir($this->importDir, 0775, true) && !is_dir($this->importDir)) {
            throw new \RuntimeException('Dossier des imports impossible à créer.');
        }
        $stored = gmdate('Ymd-His', strtotime($this->clock->stamp() . ' UTC')) . '-' . bin2hex(random_bytes(4)) . ($format === 'wxr' ? '.xml' : '.jsonl');
        if (!@copy($path, "$this->importDir/$stored")) {
            throw new \RuntimeException('Fichier du lot impossible à enregistrer.');
        }
        $this->pdo->prepare(
            'INSERT INTO import_batches (source, format, file_name, file_path, base_url, section_id, default_credit, status, launched_by, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$source, $format, mb_substr(basename($clientName), 0, 190), $stored, $base !== '' ? rtrim($base, '/') : null, $section, $credit, 'en_attente', $user->id, $this->clock->stamp()]);
        $id = (int) $this->pdo->lastInsertId();
        $this->audit->record($user->id, AuditLog::EDITORIAL, 'reprise.lancement', 'import_batch', $id, ['source', 'default_credit']);
        $this->queue->push(self::JOB, ['batch_id' => $id]);

        return $id;
    }

    /**
     * Un paquet d'import (appelé par le job). Renvoie vrai quand le lot est terminé.
     * L'avancement est enregistré après chaque article : un arrêt brutal reprend au bon endroit,
     * et un article déjà importé n'est jamais recréé (source, identifiant d'origine uniques).
     */
    public function runPacket(int $batchId, int $limit = self::PACKET): bool
    {
        $batch = $this->row($batchId);
        if ($batch === null || $batch['status'] === 'termine') {
            return true;
        }
        if ($batch['status'] === 'en_attente') {
            $this->pdo->prepare("UPDATE import_batches SET status = 'en_cours', started_at = ? WHERE id = ?")->execute([$this->clock->stamp(), $batchId]);
        }
        $launcher = $this->users->current((int) $batch['launched_by']);
        $reader = $batch['format'] === 'wxr' ? new WxrReader() : new JsonLinesReader();
        $cursor = (int) $batch['cursor_position'];
        $done = 0;
        foreach ($reader->items("$this->importDir/{$batch['file_path']}") as $position => $item) {
            if ($position < $cursor) {
                continue;
            }
            if ($done >= $limit) {
                return false;
            }
            $this->importOne($batch, $launcher, $position, $item);
            $this->pdo->prepare('UPDATE import_batches SET cursor_position = ? WHERE id = ?')->execute([$position + 1, $batchId]);
            $done++;
        }
        $this->pdo->prepare("UPDATE import_batches SET status = 'termine', finished_at = ? WHERE id = ?")->execute([$this->clock->stamp(), $batchId]);

        return true;
    }

    /** Crédit par défaut du lot (rédacteur en chef) : posé sur les images sans crédit du lot, journalisé. */
    public function setCredit(CurrentUser $user, int $batchId, string $credit): int
    {
        if (!$user->can('reprise.manage')) {
            throw ArticleRefused::forbidden('Seul le rédacteur en chef fixe le crédit par défaut d’un lot.');
        }
        $this->row($batchId) ?? throw ArticleRefused::invalid('Lot introuvable.');
        $credit = mb_substr($this->html->text($credit), 0, 200);
        if ($credit === '') {
            throw ArticleRefused::invalid('Indiquez le crédit par défaut (par exemple « Archives La Dépêche du Septentrion »).');
        }
        $this->pdo->prepare('UPDATE import_batches SET default_credit = ? WHERE id = ?')->execute([$credit, $batchId]);
        $stmt = $this->pdo->prepare(
            "UPDATE media SET credit = ?, updated_at = ? WHERE (credit IS NULL OR credit = '')
             AND id IN (SELECT am.media_id FROM article_media am JOIN articles a ON a.id = am.article_id WHERE a.import_batch_id = ?)"
        );
        $stmt->execute([$credit, $this->clock->stamp(), $batchId]);
        $this->audit->record($user->id, AuditLog::EDITORIAL, 'reprise.credit', 'import_batch', $batchId, ['default_credit']);

        return $stmt->rowCount();
    }

    /** Mise en ligne du lot : seuls ses articles vérifiés paraissent, à leur date d'origine. */
    public function publishBatch(CurrentUser $user, int $batchId): int
    {
        if (!$user->can('reprise.manage') || !$user->can('editorial.publish')) {
            $this->audit->record($user->id, AuditLog::EDITORIAL, 'reprise.mise_en_ligne_refusee', 'import_batch', $batchId);
            throw ArticleRefused::forbidden('Seul le rédacteur en chef met un lot en ligne.');
        }
        $this->row($batchId) ?? throw ArticleRefused::invalid('Lot introuvable.');
        $stmt = $this->pdo->prepare('SELECT id FROM articles WHERE import_batch_id = ? AND status = ? ORDER BY original_published_at, id');
        $stmt->execute([$batchId, Status::VERIFIE]);
        $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        if ($ids === []) {
            throw ArticleRefused::conflict('Aucun article vérifié dans ce lot : rien à mettre en ligne.');
        }
        $old = $this->pdo->prepare("SELECT old_url FROM import_items WHERE article_id = ? AND status = 'importe'");
        foreach ($ids as $id) {
            $this->workflow->publishImported($user, $id);
            // L'ancienne adresse ne redirige qu'une fois l'article en ligne (FR-008, scénario 6)
            $old->execute([$id]);
            $path = parse_url((string) $old->fetchColumn(), PHP_URL_PATH);
            $new = $this->urls->forArticle($id)["article:$id:fr"] ?? null;
            if (is_string($path) && $path !== '' && $path !== '/' && $new !== null) {
                $this->redirects->add($path, $new);
            }
        }
        $this->pdo->prepare('UPDATE import_batches SET published_at = ?, published_by = ? WHERE id = ?')->execute([$this->clock->stamp(), $user->id, $batchId]);
        $this->audit->record($user->id, AuditLog::EDITORIAL, 'reprise.mise_en_ligne', 'import_batch', $batchId, ['status', 'published_at']);

        return count($ids);
    }

    // ---------- Articles du lot ----------

    public function verify(CurrentUser $user, int $articleId): void
    {
        $this->workflow->verifyImported($user, $articleId);
    }

    public function sendBack(CurrentUser $user, int $articleId, string $reason): void
    {
        $this->workflow->returnImported($user, $articleId, $reason);
    }

    /** Points bloquants qui grisent « Marquer vérifié » (texte incomplet, image sans légende ou sans crédit…). @return list<string> */
    public function problems(int $articleId): array
    {
        $article = $this->articles->find($articleId) ?? throw ArticleRefused::invalid('Article introuvable.');

        return $this->workflow->problems($article);
    }

    // ---------- Suivi ----------

    /** @return array<string, mixed>|null le lot et ses compteurs */
    public function batch(int $id): ?array
    {
        $row = $this->row($id);
        if ($row === null) {
            return null;
        }
        $items = $this->pdo->prepare('SELECT status, COUNT(*) FROM import_items WHERE batch_id = ? GROUP BY status');
        $items->execute([$id]);
        $byItem = $items->fetchAll(PDO::FETCH_KEY_PAIR);
        $articles = $this->pdo->prepare('SELECT status, COUNT(*) FROM articles WHERE import_batch_id = ? GROUP BY status');
        $articles->execute([$id]);
        $byStatus = $articles->fetchAll(PDO::FETCH_KEY_PAIR);
        $launcher = $this->users->row((int) $row['launched_by']);

        return $row + [
            'imported' => (int) ($byItem['importe'] ?? 0),
            'errors' => (int) ($byItem['erreur'] ?? 0),
            'to_verify' => (int) ($byStatus[Status::A_VERIFIER] ?? 0),
            'verified' => (int) ($byStatus[Status::VERIFIE] ?? 0),
            'returned' => (int) ($byStatus[Status::RENVOYE] ?? 0),
            'online' => (int) ($byStatus[Status::PUBLIE] ?? 0),
            'skipped' => (int) $row['skipped'],
            'cursor_position' => (int) $row['cursor_position'],
            'launched_by_name' => (string) ($launcher['name'] ?? ''),
            'format_label' => self::FORMATS[$row['format']] ?? $row['format'],
        ];
    }

    /** @return list<array<string, mixed>> lots, les plus récents d'abord */
    public function batches(): array
    {
        $ids = $this->pdo->query('SELECT id FROM import_batches ORDER BY id DESC')->fetchAll(PDO::FETCH_COLUMN);

        return array_map(fn ($id) => $this->batch((int) $id), $ids);
    }

    /** Avancement de toute la reprise (tableau de bord du directeur de la publication). @return array<string, int> */
    public function progress(): array
    {
        $totals = ['batches' => 0, 'imported' => 0, 'to_verify' => 0, 'verified' => 0, 'returned' => 0, 'online' => 0, 'errors' => 0];
        foreach ($this->batches() as $b) {
            $totals['batches']++;
            foreach (['imported', 'to_verify', 'verified', 'returned', 'online', 'errors'] as $k) {
                $totals[$k] += $b[$k];
            }
        }

        return $totals;
    }

    /**
     * Articles d'un lot pour l'écran de vérification, avec leurs points bloquants.
     *
     * @return list<array<string, mixed>>
     */
    public function articlesOf(int $batchId, string $status = '', int $limit = 100, int $offset = 0): array
    {
        $where = 'a.import_batch_id = ?';
        $params = [$batchId];
        if ($status !== '' && in_array($status, [...Status::REPRISE, Status::PUBLIE], true)) {
            $where .= ' AND a.status = ?';
            $params[] = $status;
        }
        $stmt = $this->pdo->prepare(
            "SELECT a.id, a.status, a.original_published_at, a.return_reason, a.paid, s.name_fr AS section_name, t.title, i.old_url, i.warnings
             FROM articles a JOIN sections s ON s.id = a.section_id
             JOIN article_translations t ON t.article_id = a.id AND t.lang = 'fr'
             LEFT JOIN import_items i ON i.article_id = a.id
             WHERE $where ORDER BY a.original_published_at DESC, a.id DESC LIMIT " . max(1, min($limit, 500)) . ' OFFSET ' . max(0, $offset)
        );
        $stmt->execute($params);

        return array_map(function (array $row) {
            $row['problems'] = $row['status'] === Status::A_VERIFIER ? $this->problems((int) $row['id']) : [];
            $row['warnings'] = json_decode((string) $row['warnings'], true) ?: [];

            return $row;
        }, $stmt->fetchAll());
    }

    /** @return list<array<string, mixed>> erreurs d'import du lot */
    public function errors(int $batchId): array
    {
        $stmt = $this->pdo->prepare("SELECT source_id, old_url, error, updated_at FROM import_items WHERE batch_id = ? AND status = 'erreur' ORDER BY id");
        $stmt->execute([$batchId]);

        return $stmt->fetchAll();
    }

    // ---------- Import d'un article ----------

    /** @param array<string, mixed> $batch */
    private function importOne(array $batch, ?CurrentUser $launcher, int $position, SourceItem|string $item): void
    {
        $sourceId = $item instanceof SourceItem ? $item->id : 'position-' . ($position + 1);
        $existing = $this->pdo->prepare('SELECT id, status FROM import_items WHERE source = ? AND source_id = ?');
        $existing->execute([$batch['source'], $sourceId]);
        $known = $existing->fetch() ?: null;
        if ($known !== null && $known['status'] === 'importe') {
            $this->pdo->prepare('UPDATE import_batches SET skipped = skipped + 1 WHERE id = ?')->execute([$batch['id']]);

            return;
        }
        if (is_string($item)) {
            $this->error($batch, $known, $sourceId, null, $item);

            return;
        }
        $title = mb_substr($this->html->text($item->title), 0, 250);
        if ($title === '') {
            $this->error($batch, $known, $sourceId, $item->url, 'Titre manquant : l’article n’est pas importé.');

            return;
        }
        if ($launcher === null) {
            $this->error($batch, $known, $sourceId, $item->url, 'Le compte qui a lancé le lot n’existe plus.');

            return;
        }

        try {
            $warnings = [];
            $base = $batch['base_url'] ?: $this->origin($item->url);
            $credit = (string) $batch['default_credit'];
            $hero = $item->image ? $this->image($launcher, $this->absolute($item->image, $base), $item->imageCaption, $item->imageCredit ?: $credit, $warnings) : null;
            $blocks = $this->blocks($launcher, $item->html, $base, $credit, $warnings);
            $lede = mb_substr($this->html->text($item->lede), 0, 1000) ?: $this->ledeFrom($blocks);
            $english = $item->en !== null ? [
                'title' => mb_substr($this->html->text($item->en['title']), 0, 250),
                'lede' => mb_substr($this->html->text($item->en['lede']), 0, 1000),
                'blocks' => $this->blocks($launcher, $item->en['html'], $base, $credit, $warnings),
            ] : null;
            $now = $this->clock->stamp();

            $this->pdo->beginTransaction();
            try {
                $this->pdo->prepare(
                    'INSERT INTO articles (section_id, status, origin, import_batch_id, source_key, original_published_at, hero_media_id, paid, created_by, created_at, updated_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                )->execute([$this->section($item->section, (int) $batch['section_id']), Status::A_VERIFIER, 'repris', $batch['id'], $item->id, $item->date, $hero, $item->paid ? 1 : 0, $launcher->id, $now, $now]);
                $id = (int) $this->pdo->lastInsertId();
                $this->translation($id, 'fr', $title, $lede, $blocks, $now);
                if ($english !== null && $english['title'] !== '') {
                    $this->translation($id, 'en', $english['title'], $english['lede'] ?: $this->ledeFrom($english['blocks']), $english['blocks'], $now);
                } else {
                    $this->pdo->prepare('INSERT INTO article_translations (article_id, lang, updated_at) VALUES (?, ?, ?)')->execute([$id, 'en', $now]);
                }
                $this->pdo->prepare('INSERT INTO workflow_events (subject_type, subject_id, from_status, to_status, user_id, reason, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
                    ->execute(['article', $id, '', Status::A_VERIFIER, null, 'Import du lot n° ' . $batch['id'], $now]);
                $this->item($batch, $known, $sourceId, $item->url, 'importe', $id, null, $warnings);
                $this->pdo->commit();
            } catch (\Throwable $e) {
                $this->pdo->rollBack();
                throw $e;
            }
        } catch (\Throwable $e) {
            $this->error($batch, $known, $sourceId, $item->url, 'Import impossible : ' . mb_substr($e->getMessage(), 0, 300));

            return;
        }

        // Liens de l'article : hors transaction, un échec n'annule pas l'import (il se corrige à la vérification)
        if (trim($item->author) !== '') {
            $this->authors->setForArticle($id, [$this->author($launcher, $item->author)]);
        }
        if ($item->tags !== []) {
            $this->tags->setForArticle($id, $this->tags->ensure($item->tags));
        }
        $this->media->syncArticle($id);
    }

    /**
     * @param list<string> $warnings
     * @return list<array<string, mixed>> blocs nettoyés
     */
    private function blocks(CurrentUser $launcher, string $html, ?string $base, string $credit, array &$warnings): array
    {
        $raw = (new HtmlToBlocks())->convert($html, $base, fn (string $url, string $caption, string $imageCredit) => $this->image($launcher, $url, $caption, $imageCredit ?: $credit, $warnings));

        return $this->cleaner->clean(['blocks' => $raw])->blocks;
    }

    /** @param list<string> $warnings */
    private function image(CurrentUser $launcher, ?string $url, string $caption, string $credit, array &$warnings): ?int
    {
        if ($url === null) {
            return null;
        }
        $tmp = $this->fetcher->fetch($url);
        if ($tmp === null) {
            $warnings[] = 'Image non récupérée : ' . mb_substr($url, 0, 200);

            return null;
        }
        try {
            $caption = mb_substr($this->html->text($caption), 0, 600);

            // Le texte alternatif reprend la légende d'origine (US18, scénario 8)
            return $this->media->import($launcher, $tmp, basename((string) parse_url($url, PHP_URL_PATH)), '', [
                'caption_fr' => $caption,
                'alt_fr' => mb_substr($caption, 0, 300),
                'credit' => $credit,
            ]);
        } catch (ArticleRefused $e) {
            $warnings[] = 'Image refusée (' . mb_substr($url, 0, 120) . ') : ' . $e->getMessage();

            return null;
        } finally {
            @unlink($tmp);
        }
    }

    /** @param list<array<string, mixed>> $blocks */
    private function translation(int $id, string $lang, string $title, string $lede, array $blocks, string $now): void
    {
        $json = (new Cleaned($blocks, []))->json();
        $complete = $title !== '' && $lede !== '' && $blocks !== [];
        $this->pdo->prepare(
            'INSERT INTO article_translations (article_id, lang, title, slug, lede, blocks, body_text, ready_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$id, $lang, $title, $this->freeSlug($lang, Slug::make($title) ?: "article-$id"), $lede, $json, $this->renderer->plainText($blocks), $complete ? $now : null, $now]);
    }

    /** Chapeau absent de la source : début du premier paragraphe, coupé au mot. @param list<array<string, mixed>> $blocks */
    private function ledeFrom(array $blocks): string
    {
        foreach ($blocks as $block) {
            if ($block['type'] === 'paragraph') {
                $text = $this->html->text((string) $block['data']['text']);
                if (mb_strlen($text) <= self::LEDE_MAX) {
                    return $text;
                }
                $cut = mb_substr($text, 0, self::LEDE_MAX);
                $space = mb_strrpos($cut, ' ');

                return rtrim(mb_substr($cut, 0, $space !== false && $space > 100 ? $space : self::LEDE_MAX), ' ,;:') . '…';
            }
        }

        return '';
    }

    private function freeSlug(string $lang, string $slug): string
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM article_translations WHERE lang = ? AND slug = ?');
        for ($base = $slug, $n = 2; ; $n++) {
            $stmt->execute([$lang, $slug]);
            if (!$stmt->fetchColumn()) {
                return $slug;
            }
            $slug = substr($base, 0, Slug::MAX - 4) . "-$n";
        }
    }

    /** Rubrique d'origine retrouvée par son nom ou son adresse, sinon la rubrique par défaut du lot. */
    private function section(string $name, int $default): int
    {
        $name = trim($name);
        if ($name === '') {
            return $default;
        }
        $stmt = $this->pdo->prepare('SELECT id FROM sections WHERE slug_fr = ? OR LOWER(name_fr) = LOWER(?) ORDER BY parent_id IS NOT NULL, id LIMIT 1');
        $stmt->execute([Slug::make($name), $name]);
        $id = $stmt->fetchColumn();

        return $id === false ? $default : (int) $id;
    }

    private function author(CurrentUser $launcher, string $name): int
    {
        $name = mb_substr($this->html->text($name), 0, 160);
        $stmt = $this->pdo->prepare('SELECT id FROM authors WHERE LOWER(name) = LOWER(?)');
        $stmt->execute([$name]);
        $id = $stmt->fetchColumn();

        return $id === false ? $this->authors->create($launcher, ['name' => $name]) : (int) $id;
    }

    private function origin(?string $url): ?string
    {
        $parts = $url ? parse_url($url) : false;

        return is_array($parts) && isset($parts['scheme'], $parts['host']) ? $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') : null;
    }

    private function absolute(string $src, ?string $base): ?string
    {
        $src = trim($src);
        if (preg_match('#^https?://#i', $src)) {
            return $src;
        }

        return $base !== null && $src !== '' && !str_starts_with($src, 'data:') ? rtrim($base, '/') . '/' . ltrim($src, '/') : null;
    }

    /**
     * @param array<string, mixed> $batch
     * @param array<string, mixed>|null $known
     */
    private function error(array $batch, ?array $known, string $sourceId, ?string $url, string $message): void
    {
        $this->item($batch, $known, $sourceId, $url, 'erreur', null, $message, []);
    }

    /**
     * @param array<string, mixed> $batch
     * @param array<string, mixed>|null $known ligne existante (import en erreur que l'on retente)
     * @param list<string> $warnings
     */
    private function item(array $batch, ?array $known, string $sourceId, ?string $url, string $status, ?int $articleId, ?string $error, array $warnings): void
    {
        $now = $this->clock->stamp();
        $url = $url !== null ? mb_substr($url, 0, 500) : null;
        $warnings = $warnings === [] ? null : json_encode($warnings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($known !== null) {
            $this->pdo->prepare('UPDATE import_items SET batch_id = ?, old_url = ?, article_id = ?, status = ?, error = ?, warnings = ?, updated_at = ? WHERE id = ?')
                ->execute([$batch['id'], $url, $articleId, $status, $error, $warnings, $now, $known['id']]);

            return;
        }
        $this->pdo->prepare('INSERT INTO import_items (batch_id, source, source_id, old_url, article_id, status, error, warnings, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$batch['id'], $batch['source'], $sourceId, $url, $articleId, $status, $error, $warnings, $now, $now]);
    }

    /** @return array<string, mixed>|null */
    private function row(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM import_batches WHERE id = ?');
        $stmt->execute([$id]);

        return $stmt->fetch() ?: null;
    }
}
