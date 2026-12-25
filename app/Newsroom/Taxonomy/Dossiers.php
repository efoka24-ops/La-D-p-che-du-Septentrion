<?php

declare(strict_types=1);

namespace App\Newsroom\Taxonomy;

use App\Common\Audit\AuditLog;
use App\Common\Auth\CurrentUser;
use App\Common\Clock;
use App\Common\Text\Slug;
use App\Newsroom\Articles\ArticleRefused;
use App\Public\Redirects;
use App\Public\Urls;
use PDO;

/** Dossiers (US4, scénario 4) : articles rattachés dans un ordre choisi, page publique, visibles dans leur rubrique. */
final class Dossiers
{
    public function __construct(private PDO $pdo, private Clock $clock, private AuditLog $audit, private Redirects $redirects)
    {
    }

    /** @param array<string, mixed> $data */
    public function create(CurrentUser $user, array $data): int
    {
        $this->authorise($user);
        $row = $this->clean($data, 0);
        $now = $this->clock->stamp();
        $this->pdo->prepare('INSERT INTO dossiers (section_id, title_fr, title_en, slug_fr, slug_en, intro_fr, intro_en, hero_media_id, visible, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$row['section_id'], $row['title_fr'], $row['title_en'], $row['slug_fr'], $row['slug_en'], $row['intro_fr'], $row['intro_en'], $row['hero_media_id'], $row['visible'], $user->id, $now, $now]);
        $id = (int) $this->pdo->lastInsertId();
        $this->audit->record($user->id, AuditLog::EDITORIAL, 'dossier.creation', 'dossier', $id, ['title_fr', 'title_en']);

        return $id;
    }

    /** @param array<string, mixed> $data */
    public function update(CurrentUser $user, int $id, array $data): void
    {
        $this->authorise($user);
        $current = $this->find($id) ?? throw ArticleRefused::invalid('Dossier introuvable.');
        $row = $this->clean($data + $current, $id);
        $this->pdo->prepare('UPDATE dossiers SET section_id = ?, title_fr = ?, title_en = ?, slug_fr = ?, slug_en = ?, intro_fr = ?, intro_en = ?, hero_media_id = ?, visible = ?, updated_at = ? WHERE id = ?')
            ->execute([$row['section_id'], $row['title_fr'], $row['title_en'], $row['slug_fr'], $row['slug_en'], $row['intro_fr'], $row['intro_en'], $row['hero_media_id'], $row['visible'], $this->clock->stamp(), $id]);
        foreach (['fr', 'en'] as $lang) {
            $base = Urls::page($lang, 'dossier') . '/';
            $this->redirects->add($base . $current["slug_$lang"], $base . $row["slug_$lang"]);
        }
        $this->audit->record($user->id, AuditLog::EDITORIAL, 'dossier.modification', 'dossier', $id, ['title_fr', 'title_en', 'visible']);
    }

    /** @param list<int|string> $articleIds dans l'ordre voulu */
    public function setArticles(CurrentUser $user, int $id, array $articleIds): void
    {
        $this->authorise($user);
        $this->find($id) ?? throw ArticleRefused::invalid('Dossier introuvable.');
        $this->pdo->prepare('DELETE FROM dossier_articles WHERE dossier_id = ?')->execute([$id]);
        $insert = $this->pdo->prepare('INSERT INTO dossier_articles (dossier_id, article_id, position) SELECT ?, id, ? FROM articles WHERE id = ?');
        foreach (array_values(array_unique(array_map('intval', $articleIds))) as $i => $article) {
            $insert->execute([$id, $i + 1, $article]);
        }
        $this->audit->record($user->id, AuditLog::EDITORIAL, 'dossier.articles', 'dossier', $id, ['article_id']);
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM dossiers WHERE id = ?');
        $stmt->execute([$id]);

        return $stmt->fetch() ?: null;
    }

    /** @return array<string, mixed>|null dossier visible, pour sa page publique */
    public function findBySlug(string $slug, string $lang): ?array
    {
        $column = $lang === 'en' ? 'slug_en' : 'slug_fr';
        $stmt = $this->pdo->prepare("SELECT * FROM dossiers WHERE $column = ? AND visible = 1");
        $stmt->execute([$slug]);

        return $stmt->fetch() ?: null;
    }

    /** @return list<int> */
    public function articleIds(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT article_id FROM dossier_articles WHERE dossier_id = ? ORDER BY position');
        $stmt->execute([$id]);

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        return $this->pdo->query('SELECT d.*, s.name_fr AS section_name, COUNT(da.article_id) AS articles FROM dossiers d LEFT JOIN sections s ON s.id = d.section_id LEFT JOIN dossier_articles da ON da.dossier_id = d.id GROUP BY d.id ORDER BY d.created_at DESC, d.id DESC')->fetchAll();
    }

    /** @return list<array{title: string, url: string}> dossiers visibles d'une rubrique (et de ses sous-rubriques) */
    public function forSection(int $sectionId, string $lang): array
    {
        $lang = $lang === 'en' ? 'en' : 'fr';
        $stmt = $this->pdo->prepare("SELECT d.title_$lang AS title, d.slug_$lang AS slug FROM dossiers d LEFT JOIN sections s ON s.id = d.section_id WHERE d.visible = 1 AND (d.section_id = ? OR s.parent_id = ?) ORDER BY d.created_at DESC, d.id DESC");
        $stmt->execute([$sectionId, $sectionId]);

        return array_map(fn ($r) => ['title' => (string) $r['title'], 'url' => Urls::page($lang, 'dossier') . '/' . $r['slug']], $stmt->fetchAll());
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function clean(array $data, int $id): array
    {
        $row = [];
        foreach (['title_fr' => 250, 'title_en' => 250, 'intro_fr' => 2000, 'intro_en' => 2000] as $field => $max) {
            $row[$field] = mb_substr(trim(strip_tags((string) ($data[$field] ?? ''))), 0, $max);
        }
        if ($row['title_fr'] === '' || $row['title_en'] === '') {
            throw ArticleRefused::invalid('Le titre du dossier est exigé en français et en anglais.');
        }
        foreach (['fr', 'en'] as $lang) {
            $given = trim((string) ($data["slug_$lang"] ?? ''));
            $row["slug_$lang"] = $this->freeSlug($lang, Slug::make($given !== '' ? $given : $row["title_$lang"]), $id);
        }
        $row['section_id'] = (int) ($data['section_id'] ?? 0) ?: null;
        $row['hero_media_id'] = (int) ($data['hero_media_id'] ?? 0) ?: null;
        $row['visible'] = array_key_exists('visible', $data) ? (int) (bool) $data['visible'] : 1;

        return $row;
    }

    private function freeSlug(string $lang, string $slug, int $except): string
    {
        if ($slug === '') {
            throw ArticleRefused::invalid('Adresse de dossier invalide.');
        }
        $stmt = $this->pdo->prepare("SELECT 1 FROM dossiers WHERE slug_$lang = ? AND id <> ?");
        for ($base = $slug, $n = 2; ; $n++) {
            $stmt->execute([$slug, $except]);
            if (!$stmt->fetchColumn()) {
                return $slug;
            }
            $slug = "$base-$n";
        }
    }

    private function authorise(CurrentUser $user): void
    {
        if (!$user->can('editorial.review')) {
            throw ArticleRefused::forbidden('Les dossiers sont gérés par le secrétariat de rédaction et le rédacteur en chef.');
        }
    }
}
