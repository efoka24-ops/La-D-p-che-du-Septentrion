<?php

declare(strict_types=1);

namespace App\Newsroom\Media;

use App\Common\Audit\AuditLog;
use App\Common\Auth\CurrentUser;
use App\Common\Clock;
use App\Newsroom\Articles\ArticleRefused;
use App\Newsroom\Blocks\Cleaned;
use App\Newsroom\Blocks\EmbedUrl;
use PDO;

/**
 * Médiathèque (T036, FR-005) : import d'images (JPG, PNG, WebP, 10 Mo au plus), tailles WebP,
 * métadonnées retirées, liens vidéo et son, crédits et droits, contrôles avant publication.
 */
final class MediaLibrary
{
    public const MAX_BYTES = 10 * 1024 * 1024;
    public const WIDTHS = [160, 400, 800, 1200];
    public const RIGHTS = ['propriete' => 'Propriété du journal', 'agence' => 'Agence (durée limitée)', 'usage_unique' => 'Usage unique'];
    private const TEXT = ['caption_fr' => 600, 'caption_en' => 600, 'alt_fr' => 300, 'alt_en' => 300, 'credit' => 200];

    public function __construct(
        private PDO $pdo,
        private Clock $clock,
        private AuditLog $audit,
        private ImageProcessor $images,
        private string $storageDir,
        private string $publicDir,
        private string $publicUrl = '/media',
    ) {
        $this->storageDir = rtrim($storageDir, '/\\');
        $this->publicDir = rtrim($publicDir, '/\\');
    }

    /**
     * Importe une image envoyée par la rédaction. Une image déjà présente (même empreinte) n'est pas dupliquée.
     *
     * @param array<string, mixed> $meta
     */
    public function import(CurrentUser $user, string $tmpPath, string $clientName, string $clientType, array $meta): int
    {
        if (!$user->can('media.manage')) {
            throw ArticleRefused::forbidden('Vous n’avez pas la permission « médiathèque ».');
        }
        if (preg_match('#^(video|audio)/#', $clientType) || preg_match('/\.(mp4|mov|avi|mkv|webm|mp3|wav|ogg|m4a|aac)$/i', $clientName)) {
            throw ArticleRefused::invalid('Les vidéos et les sons ne sont pas hébergés : ajoutez un lien YouTube, Facebook ou SoundCloud.');
        }
        $bytes = (int) @filesize($tmpPath);
        if ($bytes > self::MAX_BYTES) {
            throw ArticleRefused::invalid('L’image dépasse 10 Mo : réduisez-la avant de l’importer.');
        }
        $mime = $bytes > 0 ? $this->images->detect($tmpPath) : null;
        if ($mime === null) {
            throw ArticleRefused::invalid('Formats acceptés : JPG, PNG ou WebP.');
        }
        [$w, $h] = $this->images->size($tmpPath);
        if ($w * $h > ImageProcessor::MAX_PIXELS) {
            throw ArticleRefused::invalid('Image trop grande (plus de 24 millions de pixels) : réduisez-la avant de l’importer.');
        }
        $hash = hash_file('sha256', $tmpPath);
        $existing = $this->pdo->prepare("SELECT id FROM media WHERE hash = ? AND kind = 'image'");
        $existing->execute([$hash]);
        if (($id = $existing->fetchColumn()) !== false) {
            return (int) $id;
        }

        $image = $this->images->load($tmpPath, $mime);
        $now = $this->clock->stamp();
        $fields = $this->meta($meta);
        $this->pdo->prepare(
            'INSERT INTO media (kind, mime, width, height, bytes, hash, caption_fr, caption_en, alt_fr, alt_en, credit, rights, rights_until, created_by, created_at, updated_at)
             VALUES (\'image\', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$mime, imagesx($image), imagesy($image), $bytes, $hash, ...array_values($fields), $user->id, $now, $now]);
        $id = (int) $this->pdo->lastInsertId();

        $relative = gmdate('Y/m', strtotime($now . ' UTC')) . "/$id-" . substr($hash, 0, 10) . '.' . ImageProcessor::MIMES[$mime];
        $this->images->saveOriginal($image, $mime, $this->storageDir . '/' . $relative);
        $this->pdo->prepare('UPDATE media SET original_path = ?, bytes = ? WHERE id = ?')->execute([$relative, (int) filesize($this->storageDir . '/' . $relative), $id]);
        $this->generate($id, $image, null);
        $this->audit->record($user->id, AuditLog::EDITORIAL, 'media.import', 'media', $id, array_keys($fields));

        return $id;
    }

    /** @param array<string, mixed> $meta */
    public function addLink(CurrentUser $user, string $url, array $meta): int
    {
        if (!$user->can('media.manage')) {
            throw ArticleRefused::forbidden('Vous n’avez pas la permission « médiathèque ».');
        }
        $embed = EmbedUrl::parse($url) ?? throw ArticleRefused::invalid('Lien refusé : seuls YouTube, Facebook ou SoundCloud sont acceptés.');
        $now = $this->clock->stamp();
        $fields = $this->meta($meta);
        $this->pdo->prepare(
            'INSERT INTO media (kind, url, service, caption_fr, caption_en, alt_fr, alt_en, credit, rights, rights_until, created_by, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$embed->service === 'soundcloud' ? 'audio' : 'video', $embed->url, $embed->service, ...array_values($fields), $user->id, $now, $now]);
        $id = (int) $this->pdo->lastInsertId();
        $this->audit->record($user->id, AuditLog::EDITORIAL, 'media.lien', 'media', $id, ['url']);

        return $id;
    }

    /** @param array<string, mixed> $meta */
    public function update(CurrentUser $user, int $id, array $meta): void
    {
        if (!$user->can('media.manage')) {
            throw ArticleRefused::forbidden('Vous n’avez pas la permission « médiathèque ».');
        }
        $media = $this->find($id) ?? throw ArticleRefused::invalid('Média introuvable.');
        $fields = $this->meta($meta + $media);
        $changed = array_keys(array_filter($fields, fn ($v, $k) => (string) $v !== (string) ($media[$k] ?? ''), ARRAY_FILTER_USE_BOTH));
        if ($changed === []) {
            return;
        }
        $sets = implode(', ', array_map(fn ($k) => "$k = ?", array_keys($fields)));
        $this->pdo->prepare("UPDATE media SET $sets, updated_at = ? WHERE id = ?")->execute([...array_values($fields), $this->clock->stamp(), $id]);
        $this->audit->record($user->id, AuditLog::EDITORIAL, 'media.modification', 'media', $id, $changed);
    }

    /** Recadrage à un format, centré sur le point choisi (fractions de 0 à 1). Les tailles sont refaites. */
    public function crop(CurrentUser $user, int $id, string $ratio, float $fx, float $fy): void
    {
        if (!$user->can('media.manage')) {
            throw ArticleRefused::forbidden('Vous n’avez pas la permission « médiathèque ».');
        }
        $media = $this->find($id) ?? throw ArticleRefused::invalid('Média introuvable.');
        if ($media['kind'] !== 'image') {
            throw ArticleRefused::invalid('Seule une image se recadre.');
        }
        $crop = $ratio === 'original' ? null : ImageProcessor::cropFor((int) $media['width'], (int) $media['height'], $ratio, $fx, $fy);
        if ($ratio !== 'original' && $crop === null) {
            throw ArticleRefused::invalid('Format de recadrage inconnu.');
        }
        $image = $this->images->load($this->storageDir . '/' . $media['original_path'], (string) $media['mime']);
        $this->pdo->prepare('UPDATE media SET crop = ?, updated_at = ? WHERE id = ?')->execute([$crop ? json_encode($crop) : null, $this->clock->stamp(), $id]);
        $this->generate($id, $image, $crop);
        $this->audit->record($user->id, AuditLog::EDITORIAL, 'media.recadrage', 'media', $id, ['crop']);
    }

    public function delete(CurrentUser $user, int $id): void
    {
        if (!$user->can('media.manage')) {
            throw ArticleRefused::forbidden('Vous n’avez pas la permission « médiathèque ».');
        }
        $media = $this->find($id) ?? throw ArticleRefused::invalid('Média introuvable.');
        if (($usage = $this->usage($id)) !== []) {
            throw ArticleRefused::conflict(sprintf('Ce média est utilisé par %d article(s) : il ne peut pas être supprimé.', count($usage)));
        }
        foreach ($media['variants'] as $v) {
            @unlink($this->publicDir . '/' . $v['path']);
        }
        if ($media['original_path']) {
            @unlink($this->storageDir . '/' . $media['original_path']);
        }
        $this->pdo->prepare('DELETE FROM media_variants WHERE media_id = ?')->execute([$id]);
        $this->pdo->prepare('DELETE FROM media WHERE id = ?')->execute([$id]);
        $this->audit->record($user->id, AuditLog::EDITORIAL, 'media.suppression', 'media', $id);
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM media WHERE id = ?');
        $stmt->execute([$id]);
        $media = $stmt->fetch();
        if (!$media) {
            return null;
        }
        $v = $this->pdo->prepare('SELECT width, height, path, bytes FROM media_variants WHERE media_id = ? ORDER BY width');
        $v->execute([$id]);
        $media['variants'] = $v->fetchAll();
        $media['thumb'] = $media['variants'] ? $this->publicUrl . '/' . $media['variants'][0]['path'] : null;
        $media['flags'] = $this->flags($media);

        return $media;
    }

    /**
     * @param array{kind?: string, q?: string, alerte?: string} $filters
     * @return list<array<string, mixed>>
     */
    public function list(array $filters = [], int $limit = 60): array
    {
        $where = ['1 = 1'];
        $params = [];
        if (!empty($filters['kind'])) {
            $where[] = 'kind = ?';
            $params[] = $filters['kind'];
        }
        if (($q = trim((string) ($filters['q'] ?? ''))) !== '') {
            $where[] = '(caption_fr LIKE ? OR caption_en LIKE ? OR alt_fr LIKE ? OR alt_en LIKE ? OR credit LIKE ?)';
            array_push($params, ...array_fill(0, 5, "%$q%"));
        }
        if (($filters['alerte'] ?? '') === 'droits') {
            $where[] = "((rights = 'agence' AND rights_until IS NOT NULL) OR rights = 'usage_unique')";
        }
        if (($filters['alerte'] ?? '') === 'incomplet') {
            $where[] = "(credit IS NULL OR credit = '' OR alt_fr IS NULL OR alt_fr = '' OR alt_en IS NULL OR alt_en = '')";
        }
        $stmt = $this->pdo->prepare('SELECT id FROM media WHERE ' . implode(' AND ', $where) . ' ORDER BY id DESC LIMIT ' . max(1, min($limit, 300)));
        $stmt->execute($params);
        $rows = array_map(fn ($id) => $this->find((int) $id), $stmt->fetchAll(PDO::FETCH_COLUMN));
        if (($filters['alerte'] ?? '') === 'droits') {
            $rows = array_values(array_filter($rows, fn ($m) => $m['flags'] !== []));
        }

        return $rows;
    }

    /** @return list<array<string, mixed>> articles qui utilisent le média */
    public function usage(int $id): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT DISTINCT a.id, a.status, t.title FROM article_media am JOIN articles a ON a.id = am.article_id
             LEFT JOIN article_translations t ON t.article_id = a.id AND t.lang = 'fr' WHERE am.media_id = ? ORDER BY a.id"
        );
        $stmt->execute([$id]);

        return $stmt->fetchAll();
    }

    /** Recalcule les médias utilisés par un article (image principale et blocs image des deux langues). */
    public function syncArticle(int $articleId): void
    {
        $stmt = $this->pdo->prepare('SELECT hero_media_id FROM articles WHERE id = ?');
        $stmt->execute([$articleId]);
        $hero = $stmt->fetchColumn();
        $rows = [];
        if ($hero) {
            $rows[] = [(int) $hero, 'hero'];
        }
        $blocks = $this->pdo->prepare('SELECT blocks FROM article_translations WHERE article_id = ?');
        $blocks->execute([$articleId]);
        foreach ($blocks->fetchAll(PDO::FETCH_COLUMN) as $json) {
            foreach (Cleaned::decode($json) as $block) {
                if ($block['type'] === 'image') {
                    $rows[] = [(int) $block['data']['media_id'], 'body'];
                }
            }
        }
        $this->pdo->prepare('DELETE FROM article_media WHERE article_id = ?')->execute([$articleId]);
        $insert = $this->pdo->prepare('INSERT INTO article_media (article_id, media_id, role) SELECT ?, id, ? FROM media WHERE id = ?');
        foreach (array_unique(array_map(fn ($r) => $r[0] . ':' . $r[1], $rows)) as $key) {
            [$media, $role] = explode(':', $key);
            $insert->execute([$articleId, $role, (int) $media]);
        }
    }

    /**
     * Contrôle avant validation (Workflow::addCheck) : chaque image de l'article est documentée et utilisable.
     *
     * @param array<string, array<string, mixed>> $translations
     * @return list<string>
     */
    public function problemsFor(array $article, array $translations): array
    {
        $this->syncArticle((int) $article['id']);
        $stmt = $this->pdo->prepare('SELECT DISTINCT media_id FROM article_media WHERE article_id = ?');
        $stmt->execute([$article['id']]);
        $repris = $article['origin'] === 'repris';
        $problems = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $mediaId) {
            $media = $this->find((int) $mediaId);
            if ($media === null) {
                continue;
            }
            $missing = [];
            if (trim((string) $media['credit']) === '') {
                $missing[] = 'crédit manquant';
            }
            foreach ($repris ? ['fr'] : ['fr', 'en'] as $lang) {
                $name = $lang === 'fr' ? 'en français' : 'en anglais';
                if (trim((string) $media["caption_$lang"]) === '') {
                    $missing[] = "légende $name manquante";
                }
                if (trim((string) $media["alt_$lang"]) === '') {
                    $missing[] = "texte alternatif $name manquant";
                }
            }
            foreach ($this->flags($media, (int) $article['id']) as $flag) {
                $missing[] = mb_strtolower($flag);
            }
            if ($missing !== []) {
                $problems[] = 'Image n° ' . $media['id'] . ' : ' . implode(', ', $missing) . '.';
            }
        }

        return $problems;
    }

    /**
     * Alertes de droits (US5, scénario 3).
     *
     * @return list<string>
     */
    public function flags(array $media, ?int $forArticle = null): array
    {
        $flags = [];
        $today = substr($this->clock->stamp(), 0, 10);
        if ($media['rights_until'] !== null && (string) $media['rights_until'] < $today) {
            $flags[] = 'Droits expirés le ' . date('d/m/Y', strtotime((string) $media['rights_until']));
        }
        if ($media['rights'] === 'usage_unique') {
            $stmt = $this->pdo->prepare("SELECT COUNT(DISTINCT a.id) FROM article_media am JOIN articles a ON a.id = am.article_id WHERE am.media_id = ? AND a.first_published_at IS NOT NULL AND a.id <> ?");
            $stmt->execute([$media['id'], $forArticle ?? 0]);
            if ((int) $stmt->fetchColumn() > 0) {
                $flags[] = 'Usage unique atteint (déjà publiée)';
            }
        }

        return $flags;
    }

    /** Résolveur pour le rendu public (BlockContext::media). */
    public function resolver(): \Closure
    {
        return function (int $id, string $lang): ?array {
            $media = $this->find($id);
            if ($media === null || $media['kind'] !== 'image' || $media['variants'] === []) {
                return null;
            }
            $variants = array_values(array_filter($media['variants'], fn ($v) => (int) $v['width'] > 160)) ?: $media['variants'];
            $main = $variants[min(1, count($variants) - 1)];
            $other = $lang === 'en' ? 'fr' : 'en';

            return [
                'src' => $this->publicUrl . '/' . $main['path'],
                'srcset' => implode(', ', array_map(fn ($v) => $this->publicUrl . '/' . $v['path'] . ' ' . $v['width'] . 'w', $variants)),
                'width' => (int) $main['width'],
                'height' => (int) $main['height'],
                'alt' => (string) ($media["alt_$lang"] ?: $media["alt_$other"]),
                'caption' => (string) ($media["caption_$lang"] ?: ''),
                'credit' => (string) $media['credit'],
                'share' => $this->publicUrl . '/' . $variants[count($variants) - 1]['path'], // la plus grande, pour les réseaux
            ];
        };
    }

    /**
     * @param array<string, mixed> $meta
     * @return array<string, mixed> champs nettoyés, dans l'ordre des colonnes
     */
    private function meta(array $meta): array
    {
        $out = [];
        foreach (self::TEXT as $field => $max) {
            $out[$field] = mb_substr(trim(strip_tags((string) ($meta[$field] ?? ''))), 0, $max);
        }
        $rights = (string) ($meta['rights'] ?? 'propriete');
        $out['rights'] = array_key_exists($rights, self::RIGHTS) ? $rights : 'propriete';
        $until = (string) ($meta['rights_until'] ?? '');
        $out['rights_until'] = preg_match('/^\d{4}-\d{2}-\d{2}$/', $until) ? $until : null;

        return $out;
    }

    /** @param array{x: float, y: float, w: float, h: float}|null $crop */
    private function generate(int $id, \GdImage $image, ?array $crop): void
    {
        $old = $this->pdo->prepare('SELECT path FROM media_variants WHERE media_id = ?');
        $old->execute([$id]);
        foreach ($old->fetchAll(PDO::FETCH_COLUMN) as $path) {
            @unlink($this->publicDir . '/' . $path);
        }
        $this->pdo->prepare('DELETE FROM media_variants WHERE media_id = ?')->execute([$id]);

        $key = substr(bin2hex(random_bytes(4)), 0, 6);
        $dir = gmdate('Y/m', strtotime($this->clock->stamp() . ' UTC'));
        $variants = $this->images->variants($this->images->crop($image, $crop), self::WIDTHS, $this->publicDir . "/$dir/$id-$key-{w}.webp");
        $insert = $this->pdo->prepare('INSERT INTO media_variants (media_id, width, height, path, bytes) VALUES (?, ?, ?, ?, ?)');
        foreach ($variants as $v) {
            $insert->execute([$id, $v['width'], $v['height'], "$dir/$id-$key-{$v['width']}.webp", $v['bytes']]);
        }
        $this->pdo->prepare('UPDATE media SET variant_key = ? WHERE id = ?')->execute([$key, $id]);
    }
}
