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

/**
 * Mots-clés (FR-021) : créés à la volée depuis l'éditeur, sans doublon à la casse près.
 * Renommer ou fusionner redirige les anciennes pages /tag/….
 */
final class Tags
{
    public function __construct(private PDO $pdo, private Clock $clock, private AuditLog $audit, private Redirects $redirects)
    {
    }

    /**
     * @param list<string> $names noms français (l'anglais reprend le français tant qu'il n'est pas traduit)
     * @return list<int>
     */
    public function ensure(array $names): array
    {
        $ids = [];
        foreach ($names as $name) {
            $name = mb_substr(trim(strip_tags((string) $name)), 0, 80);
            $slug = Slug::make($name);
            if ($slug === '') {
                continue;
            }
            $stmt = $this->pdo->prepare('SELECT id FROM tags WHERE slug_fr = ?');
            $stmt->execute([$slug]);
            $id = $stmt->fetchColumn();
            if ($id === false) {
                $this->pdo->prepare('INSERT INTO tags (name_fr, name_en, slug_fr, slug_en, created_at) VALUES (?, ?, ?, ?, ?)')
                    ->execute([$name, $name, $slug, $this->freeSlug('en', $slug, 0), $this->clock->stamp()]);
                $id = $this->pdo->lastInsertId();
            }
            $ids[] = (int) $id;
        }

        return array_values(array_unique($ids));
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM tags WHERE id = ?');
        $stmt->execute([$id]);

        return $stmt->fetch() ?: null;
    }

    /** @return list<array<string, mixed>> */
    public function search(string $q, int $limit = 10): array
    {
        $stmt = $this->pdo->prepare('SELECT id, name_fr, name_en FROM tags WHERE name_fr LIKE ? OR name_en LIKE ? ORDER BY name_fr LIMIT ' . max(1, $limit));
        $stmt->execute(["%$q%", "%$q%"]);

        return $stmt->fetchAll();
    }

    /** @return list<array<string, mixed>> mots-clés et nombre d'articles, pour l'écran BO-Rubriques */
    public function all(): array
    {
        return $this->pdo->query('SELECT t.*, COUNT(at.article_id) AS articles FROM tags t LEFT JOIN article_tags at ON at.tag_id = t.id GROUP BY t.id ORDER BY t.name_fr')->fetchAll();
    }

    /** @param array{name_fr?: string, name_en?: string} $names */
    public function rename(CurrentUser $user, int $id, array $names): void
    {
        $this->authorise($user);
        $tag = $this->find($id) ?? throw ArticleRefused::invalid('Mot-clé introuvable.');
        $sets = [];
        $values = [];
        foreach (['fr', 'en'] as $lang) {
            $name = trim(strip_tags((string) ($names["name_$lang"] ?? '')));
            if ($name === '' || $name === $tag["name_$lang"]) {
                continue;
            }
            $slug = $this->freeSlug($lang, Slug::make($name), $id);
            array_push($sets, "name_$lang = ?", "slug_$lang = ?");
            array_push($values, mb_substr($name, 0, 80), $slug);
            $this->redirects->add(Urls::page($lang, 'tag') . '/' . $tag["slug_$lang"], Urls::page($lang, 'tag') . '/' . $slug);
        }
        if ($sets === []) {
            return;
        }
        $this->pdo->prepare('UPDATE tags SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute([...$values, $id]);
        $this->audit->record($user->id, AuditLog::EDITORIAL, 'mot_cle.renommage', 'tag', $id, ['name_fr', 'name_en']);
    }

    /** Fusionne « from » dans « into » : les articles passent sur « into », l'ancienne page redirige. */
    public function merge(CurrentUser $user, int $from, int $into): void
    {
        $this->authorise($user);
        $source = $this->find($from) ?? throw ArticleRefused::invalid('Mot-clé introuvable.');
        $target = $this->find($into) ?? throw ArticleRefused::invalid('Mot-clé introuvable.');
        if ($from === $into) {
            throw ArticleRefused::invalid('Choisissez deux mots-clés différents.');
        }
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('INSERT INTO article_tags (article_id, tag_id) SELECT article_id, ? FROM article_tags WHERE tag_id = ? AND article_id NOT IN (SELECT article_id FROM article_tags WHERE tag_id = ?)')
                ->execute([$into, $from, $into]);
            $this->pdo->prepare('DELETE FROM article_tags WHERE tag_id = ?')->execute([$from]);
            $this->pdo->prepare('DELETE FROM tags WHERE id = ?')->execute([$from]);
            foreach (['fr', 'en'] as $lang) {
                $this->redirects->add(Urls::page($lang, 'tag') . '/' . $source["slug_$lang"], Urls::page($lang, 'tag') . '/' . $target["slug_$lang"]);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        $this->audit->record($user->id, AuditLog::EDITORIAL, 'mot_cle.fusion', 'tag', $into, ['tag_id']);
    }

    /** @return list<array<string, mixed>> */
    public function forArticle(int $articleId): array
    {
        $stmt = $this->pdo->prepare('SELECT t.* FROM tags t JOIN article_tags at ON at.tag_id = t.id WHERE at.article_id = ? ORDER BY t.name_fr');
        $stmt->execute([$articleId]);

        return $stmt->fetchAll();
    }

    /** @param list<int> $tagIds */
    public function setForArticle(int $articleId, array $tagIds): void
    {
        $this->pdo->prepare('DELETE FROM article_tags WHERE article_id = ?')->execute([$articleId]);
        $insert = $this->pdo->prepare('INSERT INTO article_tags (article_id, tag_id) VALUES (?, ?)');
        foreach (array_unique(array_map('intval', $tagIds)) as $tag) {
            if ($this->find($tag) !== null) {
                $insert->execute([$articleId, $tag]);
            }
        }
    }

    private function freeSlug(string $lang, string $slug, int $except): string
    {
        $stmt = $this->pdo->prepare("SELECT 1 FROM tags WHERE slug_$lang = ? AND id <> ?");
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
        if (!$user->can('sections.manage')) {
            throw ArticleRefused::forbidden('Seul le rédacteur en chef renomme ou fusionne les mots-clés.');
        }
    }
}
