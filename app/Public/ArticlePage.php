<?php

declare(strict_types=1);

namespace App\Public;

use App\Common\Time;
use App\Newsroom\Blocks\BlockRenderer;
use App\Newsroom\Blocks\Cleaned;
use PDO;

/**
 * Données d'une page article, communes au site public et à l'aperçu du back-office.
 * Ne lit que l'article, sa traduction, sa rubrique, ses auteurs et ses médias.
 */
final class ArticlePage
{
    /** @param (\Closure(int, string): ?array)|null $media */
    public function __construct(private PDO $pdo, private BlockRenderer $renderer, private ?\Closure $media = null)
    {
    }

    public function withMedia(\Closure $media): self
    {
        return new self($this->pdo, $this->renderer, $media);
    }

    /**
     * @param array<string, mixed> $article ligne de « articles »
     * @param array<string, mixed> $translation ligne de « article_translations » (ou version restaurée)
     * @return array<string, mixed>
     */
    public function build(array $article, array $translation, string $lang): array
    {
        $blocks = Cleaned::decode($translation['blocks'] ?? null);
        $context = new PageContext($this->pdo, $lang, $this->media);
        $section = $this->section((int) $article['section_id'], $lang);
        $published = $article['origin'] === 'repris' && $article['original_published_at'] ? $article['original_published_at'] : $article['first_published_at'];
        $hero = $article['hero_media_id'] ? $context->media((int) $article['hero_media_id']) : null;

        return [
            'id' => (int) $article['id'],
            'lang' => $lang,
            'kicker' => (string) $translation['kicker'],
            'title' => (string) $translation['title'],
            'lede' => (string) ($translation['lede'] ?? ''),
            'description' => (string) $translation['description'] !== '' ? (string) $translation['description'] : (string) ($translation['lede'] ?? ''),
            'slug' => (string) ($translation['slug'] ?? ''),
            'body' => $this->renderer->render($blocks, $context),
            'reading_minutes' => $this->renderer->readingMinutes($blocks),
            'section' => $section,
            'authors' => $this->authors($article, $lang),
            'published_at' => $published,
            'published_local' => Time::local($published),
            'updated_at' => $article['published_at'] !== $article['first_published_at'] ? $article['published_at'] : null,
            'updated_local' => $article['published_at'] !== $article['first_published_at'] ? Time::local($article['published_at']) : '',
            'hero' => $hero,
            'paid' => (bool) $article['paid'],
            'sponsored' => (bool) $article['sponsored'],
            'url' => $section && ($translation['slug'] ?? null) ? Urls::article($lang, $section['top_slug'], (string) $translation['slug']) : null,
        ];
    }

    /**
     * Corps HTML d'une partie des blocs (US12 : premiers paragraphes gratuits, puis la suite).
     *
     * @param list<array<string, mixed>> $blocks
     */
    public function render(array $blocks, string $lang): string
    {
        return $this->renderer->render($blocks, new PageContext($this->pdo, $lang, $this->media));
    }

    /** @return array{name: string, url: string, top_slug: string}|null */
    private function section(int $id, string $lang): ?array
    {
        $slug = $lang === 'en' ? 'slug_en' : 'slug_fr';
        $name = $lang === 'en' ? 'name_en' : 'name_fr';
        $stmt = $this->pdo->prepare("SELECT s.$name AS name, s.$slug AS slug, p.$slug AS parent_slug FROM sections s LEFT JOIN sections p ON p.id = s.parent_id WHERE s.id = ?");
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        $top = $row['parent_slug'] ?? $row['slug'];

        return [
            'name' => (string) $row['name'],
            'url' => $row['parent_slug'] ? Urls::section($lang, $row['parent_slug'], $row['slug']) : Urls::section($lang, $row['slug']),
            'top_slug' => (string) $top,
        ];
    }

    /** @return list<array{name: string, url: ?string}> */
    private function authors(array $article, string $lang): array
    {
        $slug = $lang === 'en' ? 'slug_en' : 'slug_fr';
        $stmt = $this->pdo->prepare("SELECT au.name, au.$slug AS slug FROM article_authors aa JOIN authors au ON au.id = aa.author_id WHERE aa.article_id = ? ORDER BY aa.position");
        $stmt->execute([$article['id']]);
        $rows = $stmt->fetchAll();
        if ($rows) {
            return array_map(fn ($r) => ['name' => (string) $r['name'], 'url' => Urls::page($lang, 'auteur') . '/' . $r['slug']], $rows);
        }
        $stmt = $this->pdo->prepare('SELECT name FROM users WHERE id = ?');
        $stmt->execute([$article['created_by']]);

        return [['name' => (string) $stmt->fetchColumn(), 'url' => null]];
    }
}
