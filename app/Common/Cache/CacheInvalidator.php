<?php

declare(strict_types=1);

namespace App\Common\Cache;

use App\Public\ArticleUrls;
use App\Public\Urls;
use PDO;

/**
 * Invalidation ciblée (T053) : publier, corriger, déplacer ou dépublier un article régénère sa page,
 * l'accueil, ses rubriques et ses pages d'auteur, de mot-clé et de dossier, dans les langues touchées.
 */
final class CacheInvalidator
{
    public function __construct(private PageCache $cache, private ArticleUrls $urls, private PDO $pdo)
    {
    }

    /**
     * @param list<string> $langs
     * @param list<int> $extraSections rubriques à régénérer en plus (ancienne rubrique d'un article déplacé)
     */
    public function article(int $id, array $langs = ['fr', 'en'], array $extraSections = []): void
    {
        $paths = [];
        foreach ($this->urls->forArticle($id) as $key => $url) {
            if (in_array(substr($key, -2), $langs, true)) {
                $paths[] = $url;
            }
        }
        $stmt = $this->pdo->prepare('SELECT s.id, s.parent_id FROM articles a JOIN sections s ON s.id = a.section_id WHERE a.id = ?');
        $stmt->execute([$id]);
        $sections = $extraSections;
        if ($row = $stmt->fetch()) {
            $sections[] = (int) $row['id'];
            if ($row['parent_id'] !== null) {
                $sections[] = (int) $row['parent_id'];
            }
        }
        foreach ($extraSections as $extra) {
            $parent = $this->pdo->query('SELECT parent_id FROM sections WHERE id = ' . (int) $extra)->fetchColumn();
            if ($parent) {
                $sections[] = (int) $parent;
            }
        }
        foreach ($langs as $lang) {
            $paths[] = Urls::home($lang);
            foreach (array_unique($sections) as $section) {
                $paths[] = $this->urls->sectionPath($section, $lang);
            }
            $paths = [...$paths, ...$this->related($id, $lang)];
        }
        $this->cache->forget($paths);
    }

    public function home(): void
    {
        $this->cache->forget([Urls::home('fr'), Urls::home('en')]);
    }

    public function wire(): void
    {
        $this->cache->forget([Urls::home('fr'), Urls::home('en'), Urls::page('fr', 'fil-info'), Urls::page('en', 'fil-info')]);
    }

    public function all(): void
    {
        $this->cache->clear();
    }

    /** @return list<string> pages d'auteur, de mot-clé et de dossier qui listent l'article */
    private function related(int $id, string $lang): array
    {
        $slug = $lang === 'en' ? 'slug_en' : 'slug_fr';
        $paths = [];
        foreach ([['auteur', 'authors', 'article_authors', 'author_id'], ['tag', 'tags', 'article_tags', 'tag_id'], ['dossier', 'dossiers', 'dossier_articles', 'dossier_id']] as [$page, $table, $link, $column]) {
            $stmt = $this->pdo->prepare("SELECT t.$slug FROM $table t JOIN $link l ON l.$column = t.id WHERE l.article_id = ?");
            $stmt->execute([$id]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $s) {
                $paths[] = Urls::page($lang, $page) . '/' . $s;
            }
        }

        return $paths;
    }
}
