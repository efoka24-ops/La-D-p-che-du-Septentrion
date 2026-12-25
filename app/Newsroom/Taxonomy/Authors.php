<?php

declare(strict_types=1);

namespace App\Newsroom\Taxonomy;

use App\Common\Audit\AuditLog;
use App\Common\Auth\CurrentUser;
use App\Common\Clock;
use App\Common\Text\Slug;
use App\Newsroom\Articles\ArticleRefused;
use PDO;

/** Auteurs signataires (US4, scénario 5) : présentation dans les deux langues et page publique. */
final class Authors
{
    private const TEXT = ['name' => 160, 'title_fr' => 160, 'title_en' => 160, 'bio_fr' => 2000, 'bio_en' => 2000];

    public function __construct(private PDO $pdo, private Clock $clock, private AuditLog $audit)
    {
    }

    /** @param array<string, mixed> $data */
    public function create(CurrentUser $user, array $data): int
    {
        $this->authorise($user);
        $row = $this->clean($data);
        $slug = $this->freeSlug(Slug::make($row['name']), 0);
        $now = $this->clock->stamp();
        $this->pdo->prepare('INSERT INTO authors (user_id, name, slug_fr, slug_en, title_fr, title_en, bio_fr, bio_en, photo_media_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$row['user_id'], $row['name'], $slug, $slug, $row['title_fr'], $row['title_en'], $row['bio_fr'], $row['bio_en'], $row['photo_media_id'], $now, $now]);
        $id = (int) $this->pdo->lastInsertId();
        $this->audit->record($user->id, AuditLog::EDITORIAL, 'auteur.creation', 'author', $id, ['name']);

        return $id;
    }

    /** @param array<string, mixed> $data */
    public function update(CurrentUser $user, int $id, array $data): void
    {
        $this->authorise($user);
        $this->find($id) ?? throw ArticleRefused::invalid('Auteur introuvable.');
        $row = $this->clean($data);
        $this->pdo->prepare('UPDATE authors SET user_id = ?, name = ?, title_fr = ?, title_en = ?, bio_fr = ?, bio_en = ?, photo_media_id = ?, updated_at = ? WHERE id = ?')
            ->execute([$row['user_id'], $row['name'], $row['title_fr'], $row['title_en'], $row['bio_fr'], $row['bio_en'], $row['photo_media_id'], $this->clock->stamp(), $id]);
        $this->audit->record($user->id, AuditLog::EDITORIAL, 'auteur.modification', 'author', $id, ['name', 'title', 'bio']);
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM authors WHERE id = ?');
        $stmt->execute([$id]);

        return $stmt->fetch() ?: null;
    }

    /** @return array<string, mixed>|null */
    public function findBySlug(string $slug, string $lang): ?array
    {
        $column = $lang === 'en' ? 'slug_en' : 'slug_fr';
        $stmt = $this->pdo->prepare("SELECT * FROM authors WHERE $column = ?");
        $stmt->execute([$slug]);

        return $stmt->fetch() ?: null;
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        return $this->pdo->query('SELECT au.*, COUNT(aa.article_id) AS articles FROM authors au LEFT JOIN article_authors aa ON aa.author_id = au.id GROUP BY au.id ORDER BY au.name')->fetchAll();
    }

    /** @return list<array<string, mixed>> */
    public function forArticle(int $articleId): array
    {
        $stmt = $this->pdo->prepare('SELECT au.* FROM authors au JOIN article_authors aa ON aa.author_id = au.id WHERE aa.article_id = ? ORDER BY aa.position');
        $stmt->execute([$articleId]);

        return $stmt->fetchAll();
    }

    /** @param list<int|string> $authorIds dans l'ordre de signature */
    public function setForArticle(int $articleId, array $authorIds): void
    {
        $this->pdo->prepare('DELETE FROM article_authors WHERE article_id = ?')->execute([$articleId]);
        $insert = $this->pdo->prepare('INSERT INTO article_authors (article_id, author_id, position) VALUES (?, ?, ?)');
        foreach (array_values(array_unique(array_map('intval', $authorIds))) as $i => $id) {
            if ($this->find($id) !== null) {
                $insert->execute([$articleId, $id, $i + 1]);
            }
        }
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function clean(array $data): array
    {
        $row = [];
        foreach (self::TEXT as $field => $max) {
            $value = mb_substr(trim(strip_tags((string) ($data[$field] ?? ''))), 0, $max);
            $row[$field] = $value === '' && $field !== 'name' ? null : $value;
        }
        if ($row['name'] === '') {
            throw ArticleRefused::invalid('Indiquez le nom de l’auteur.');
        }
        $row['user_id'] = (int) ($data['user_id'] ?? 0) ?: null;
        $row['photo_media_id'] = (int) ($data['photo_media_id'] ?? 0) ?: null;

        return $row;
    }

    private function freeSlug(string $slug, int $except): string
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM authors WHERE (slug_fr = ? OR slug_en = ?) AND id <> ?');
        for ($base = $slug, $n = 2; ; $n++) {
            $stmt->execute([$slug, $slug, $except]);
            if (!$stmt->fetchColumn()) {
                return $slug;
            }
            $slug = "$base-$n";
        }
    }

    private function authorise(CurrentUser $user): void
    {
        if (!$user->can('editorial.review')) {
            throw ArticleRefused::forbidden('Les pages d’auteur sont gérées par le secrétariat de rédaction et le rédacteur en chef.');
        }
    }
}
