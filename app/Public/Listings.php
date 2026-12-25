<?php

declare(strict_types=1);

namespace App\Public;

use App\Common\Time;
use PDO;

/**
 * Listes d'articles publiés pour les pages publiques (une, dossier, auteur, mot-clé) :
 * seuls les articles publiés, avec un titre et une adresse dans la langue de la page.
 */
final class Listings
{
    public function __construct(private PDO $pdo)
    {
    }

    /**
     * @param list<mixed> $params
     * @return list<array<string, mixed>>
     */
    public function cards(string $lang, string $join = '', string $where = '1 = 1', array $params = [], string $order = 'a.first_published_at DESC, a.id DESC', int $limit = 20, int $offset = 0): array
    {
        $lang = $lang === 'en' ? 'en' : 'fr';
        $stmt = $this->pdo->prepare(
            "SELECT a.id, a.first_published_at AS published_at, a.paid, a.sponsored, a.hero_media_id, t.kicker, t.title, t.lede, t.slug,
                    COALESCE(p.slug_$lang, s.slug_$lang) AS top_slug, s.name_$lang AS section_name
             FROM articles a
             JOIN article_translations t ON t.article_id = a.id AND t.lang = ?
             JOIN sections s ON s.id = a.section_id LEFT JOIN sections p ON p.id = s.parent_id
             $join
             WHERE a.status = 'publie' AND t.slug IS NOT NULL AND t.title <> '' AND ($where)
             ORDER BY $order LIMIT " . max(1, $limit) . ' OFFSET ' . max(0, $offset)
        );
        $stmt->execute([$lang, ...$params]);

        return array_map(fn (array $r) => $r + [
            'url' => Urls::article($lang, (string) $r['top_slug'], (string) $r['slug']),
            'published_local' => Time::local($r['published_at']),
        ], $stmt->fetchAll());
    }

    /** @return list<array<string, mixed>> */
    public function byAuthor(int $authorId, string $lang): array
    {
        return $this->cards($lang, 'JOIN article_authors aa ON aa.article_id = a.id', 'aa.author_id = ?', [$authorId]);
    }

    /** @return list<array<string, mixed>> */
    public function byTag(int $tagId, string $lang): array
    {
        return $this->cards($lang, 'JOIN article_tags at ON at.article_id = a.id', 'at.tag_id = ?', [$tagId]);
    }

    /** @return list<array<string, mixed>> dans l'ordre choisi pour le dossier */
    public function byDossier(int $dossierId, string $lang): array
    {
        return $this->cards($lang, 'JOIN dossier_articles da ON da.article_id = a.id', 'da.dossier_id = ?', [$dossierId], 'da.position, a.first_published_at DESC', 100);
    }

    /** @return list<array{name: string, slug: string}> menu des rubriques visibles de premier niveau */
    public function menu(string $lang): array
    {
        $lang = $lang === 'en' ? 'en' : 'fr';

        return $this->pdo->query("SELECT name_$lang AS name, slug_$lang AS slug FROM sections WHERE visible = 1 AND parent_id IS NULL ORDER BY menu_order, id")->fetchAll();
    }
}
