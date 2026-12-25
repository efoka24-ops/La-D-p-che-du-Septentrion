<?php

declare(strict_types=1);

namespace App\Public;

use PDO;

/** Adresses publiques actuelles d'articles et de rubriques, pour suivre leurs changements. */
final class ArticleUrls
{
    public function __construct(private PDO $pdo)
    {
    }

    /**
     * Adresses d'un article par langue (seules les langues qui ont un slug).
     *
     * @return array<string, string>
     */
    public function forArticle(int $id, ?int $sectionOverride = null): array
    {
        $stmt = $this->pdo->prepare('SELECT section_id FROM articles WHERE id = ?');
        $stmt->execute([$id]);
        $section = $sectionOverride ?? (int) $stmt->fetchColumn();
        $tops = $this->topSlugs($section);
        $t = $this->pdo->prepare('SELECT lang, slug FROM article_translations WHERE article_id = ? AND slug IS NOT NULL');
        $t->execute([$id]);
        $out = [];
        foreach ($t->fetchAll() as $row) {
            if (isset($tops[$row['lang']])) {
                $out["article:$id:{$row['lang']}"] = Urls::article($row['lang'], $tops[$row['lang']], (string) $row['slug']);
            }
        }

        return $out;
    }

    /**
     * Adresses d'une rubrique, de ses sous-rubriques et de leurs articles publiés.
     *
     * @return array<string, string>
     */
    public function forSectionTree(int $sectionId): array
    {
        $ids = [$sectionId, ...array_map('intval', $this->children($sectionId))];
        $out = [];
        foreach ($ids as $id) {
            foreach (['fr', 'en'] as $lang) {
                $out["section:$id:$lang"] = $this->sectionPath($id, $lang);
            }
            $stmt = $this->pdo->prepare('SELECT id FROM articles WHERE section_id = ? AND first_published_at IS NOT NULL');
            $stmt->execute([$id]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $article) {
                $out += $this->forArticle((int) $article);
            }
        }

        return $out;
    }

    public function sectionPath(int $id, string $lang): string
    {
        $slug = $lang === 'en' ? 'slug_en' : 'slug_fr';
        $stmt = $this->pdo->prepare("SELECT s.$slug AS slug, p.$slug AS parent FROM sections s LEFT JOIN sections p ON p.id = s.parent_id WHERE s.id = ?");
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        return $row['parent'] ? Urls::section($lang, $row['parent'], $row['slug']) : Urls::section($lang, $row['slug']);
    }

    /** @return array<string, string> slug de la rubrique de premier niveau, par langue */
    private function topSlugs(int $section): array
    {
        $stmt = $this->pdo->prepare('SELECT COALESCE(p.slug_fr, s.slug_fr) AS fr, COALESCE(p.slug_en, s.slug_en) AS en FROM sections s LEFT JOIN sections p ON p.id = s.parent_id WHERE s.id = ?');
        $stmt->execute([$section]);

        return $stmt->fetch() ?: [];
    }

    /** @return list<int> */
    private function children(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT id FROM sections WHERE parent_id = ?');
        $stmt->execute([$id]);

        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }
}
