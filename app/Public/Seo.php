<?php

declare(strict_types=1);

namespace App\Public;

/** Balises de partage et données structurées NewsArticle d'une page article (T060, FR-008). */
final class Seo
{
    public const PUBLISHER = 'La Dépêche du Septentrion';
    public const DEFAULT_IMAGE = '/assets/img/partage.png';

    public function __construct(private string $appUrl)
    {
        $this->appUrl = rtrim($appUrl, '/');
    }

    public static function iso(?string $utc): ?string
    {
        return $utc ? gmdate('c', (int) strtotime($utc . ' UTC')) : null;
    }

    /**
     * @param array<string, mixed> $page résultat d'ArticlePage::build
     * @return array{og: array<string, string>, jsonld: string}
     */
    public function article(array $page): array
    {
        $lang = (string) $page['lang'];
        $url = $this->appUrl . (string) $page['url'];
        $image = $page['hero'] ? $this->absolute((string) ($page['hero']['share'] ?? $page['hero']['src'])) : $this->appUrl . self::DEFAULT_IMAGE;
        $published = self::iso($page['published_at']);
        $modified = self::iso($page['updated_at']) ?? $published;
        $description = (string) $page['description'];

        $og = array_filter([
            'og:type' => 'article',
            'og:site_name' => self::PUBLISHER,
            'og:title' => (string) $page['title'],
            'og:description' => $description,
            'og:url' => $url,
            'og:image' => $image,
            'og:image:alt' => $page['hero'] ? (string) $page['hero']['alt'] : self::PUBLISHER,
            'og:locale' => $lang === 'en' ? 'en_GB' : 'fr_FR',
            'article:published_time' => (string) $published,
            'article:modified_time' => (string) $modified,
            'article:section' => (string) ($page['section']['name'] ?? ''),
        ], fn ($v) => $v !== '');

        $data = [
            '@context' => 'https://schema.org',
            '@type' => 'NewsArticle',
            'headline' => mb_substr((string) $page['title'], 0, 110),
            'description' => $description,
            'inLanguage' => $lang,
            'datePublished' => $published,
            'dateModified' => $modified,
            'mainEntityOfPage' => $url,
            'image' => [$image],
            'author' => array_map(fn ($a) => array_filter(['@type' => 'Person', 'name' => $a['name'], 'url' => $a['url'] ? $this->appUrl . $a['url'] : null]), $page['authors']),
            'publisher' => ['@type' => 'NewsMediaOrganization', 'name' => self::PUBLISHER, 'url' => $this->appUrl . '/', 'logo' => ['@type' => 'ImageObject', 'url' => $this->appUrl . self::DEFAULT_IMAGE]],
            'isAccessibleForFree' => !$page['paid'],
        ];
        if (!empty($page['paywall'])) {
            // US12, scénario 12 : la partie réservée aux abonnés est signalée aux moteurs (pas de « cloaking »)
            $data['hasPart'] = ['@type' => 'WebPageElement', 'isAccessibleForFree' => false, 'cssSelector' => '.paywall__rest'];
        }

        return ['og' => $og, 'jsonld' => json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR)];
    }

    private function absolute(string $path): string
    {
        return preg_match('#^https?://#', $path) ? $path : $this->appUrl . '/' . ltrim($path, '/');
    }
}
