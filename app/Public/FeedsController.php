<?php

declare(strict_types=1);

namespace App\Public;

use App\Common\Clock;
use PDO;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Plans de site (actualité par langue, général avec hreflang), flux RSS par langue et robots.txt
 * (T061, T062, SC-008). Produits à la demande : à jour dès la publication.
 */
final class FeedsController
{
    private const NEWS_HOURS = 48;
    private const RSS_ITEMS = 30;

    public function __construct(private PDO $pdo, private Clock $clock, private Listings $listings, private ArticleUrls $urls, private string $appUrl)
    {
        $this->appUrl = rtrim($appUrl, '/');
    }

    public function newsSitemap(ServerRequestInterface $request, ResponseInterface $response, string $lang): ResponseInterface
    {
        $since = $this->clock->now()->modify('-' . self::NEWS_HOURS . ' hours')->format('Y-m-d H:i:s');
        $items = $this->listings->cards($lang, '', "a.first_published_at >= ? AND a.origin = 'natif'", [$since], limit: 1000);
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:news="http://www.google.com/schemas/sitemap-news/0.9">' . "\n";
        foreach ($items as $a) {
            $xml .= '<url><loc>' . $this->e($this->appUrl . $a['url']) . '</loc><news:news><news:publication><news:name>' . Seo::PUBLISHER
                . '</news:name><news:language>' . $lang . '</news:language></news:publication><news:publication_date>' . Seo::iso($a['published_at'])
                . '</news:publication_date><news:title>' . $this->e((string) $a['title']) . "</news:title></news:news></url>\n";
        }

        return $this->xml($response, $xml . '</urlset>');
    }

    public function sitemap(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml">' . "\n";
        $xml .= $this->entry(['fr' => Urls::home('fr'), 'en' => Urls::home('en')], null);
        foreach ($this->pdo->query('SELECT id FROM sections WHERE visible = 1 ORDER BY parent_id, menu_order, id')->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $xml .= $this->entry(['fr' => $this->urls->sectionPath((int) $id, 'fr'), 'en' => $this->urls->sectionPath((int) $id, 'en')], null);
        }
        $stmt = $this->pdo->query("SELECT a.id, a.published_at FROM articles a WHERE a.status = 'publie' ORDER BY a.first_published_at DESC LIMIT 40000");
        foreach ($stmt->fetchAll() as $row) {
            $urls = [];
            foreach ($this->urls->forArticle((int) $row['id']) as $key => $url) {
                $urls[substr($key, -2)] = $url;
            }
            if ($urls !== []) {
                $xml .= $this->entry($urls, $row['published_at']);
            }
        }

        return $this->xml($response, $xml . '</urlset>');
    }

    public function rss(ServerRequestInterface $request, ResponseInterface $response, string $lang): ResponseInterface
    {
        $en = $lang === 'en';
        $items = $this->listings->cards($lang, '', "a.origin = 'natif'", [], limit: self::RSS_ITEMS);
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom"><channel>'
            . '<title>' . Seo::PUBLISHER . '</title>'
            . '<link>' . $this->e($this->appUrl . Urls::home($lang)) . '</link>'
            . '<atom:link href="' . $this->e($this->appUrl . Urls::prefix($lang) . '/rss.xml') . '" rel="self" type="application/rss+xml"/>'
            . '<description>' . ($en ? 'The daily news of Northern Cameroon' : 'Le quotidien de l’actualité du Grand Nord') . '</description>'
            . '<language>' . $lang . '</language>' . "\n";
        foreach ($items as $a) {
            $url = $this->e($this->appUrl . $a['url']);
            $xml .= '<item><title>' . $this->e((string) $a['title']) . '</title><link>' . $url . '</link><guid isPermaLink="true">' . $url . '</guid>'
                . '<pubDate>' . gmdate('D, d M Y H:i:s', (int) strtotime($a['published_at'] . ' UTC')) . ' +0000</pubDate>'
                . '<category>' . $this->e((string) $a['section_name']) . '</category>'
                . '<description>' . $this->e((string) $a['lede']) . "</description></item>\n";
        }
        $response = $this->xml($response, $xml . '</channel></rss>');

        return $response->withHeader('Content-Type', 'application/rss+xml; charset=utf-8');
    }

    public function robots(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $lines = ['User-agent: *', 'Disallow: /redaction/', 'Disallow: /installation/', 'Disallow: /recherche', 'Disallow: /en/search', 'Disallow: /m.php', '',
            'Sitemap: ' . $this->appUrl . '/sitemap.xml', 'Sitemap: ' . $this->appUrl . '/sitemap-news.xml', 'Sitemap: ' . $this->appUrl . '/en/sitemap-news.xml'];
        $response->getBody()->write(implode("\n", $lines) . "\n");

        return $response->withHeader('Content-Type', 'text/plain; charset=utf-8')->withHeader('Cache-Control', 'public, max-age=3600');
    }

    /** @param array<string, string> $urls adresse par langue */
    private function entry(array $urls, ?string $modified): string
    {
        $out = '';
        foreach ($urls as $lang => $url) {
            $out .= '<url><loc>' . $this->e($this->appUrl . $url) . '</loc>' . ($modified ? '<lastmod>' . Seo::iso($modified) . '</lastmod>' : '');
            foreach ($urls as $alt => $altUrl) {
                $out .= '<xhtml:link rel="alternate" hreflang="' . $alt . '" href="' . $this->e($this->appUrl . $altUrl) . '"/>';
            }
            $out .= "</url>\n";
        }

        return $out;
    }

    private function xml(ResponseInterface $response, string $xml): ResponseInterface
    {
        $response->getBody()->write($xml);

        return $response->withHeader('Content-Type', 'application/xml; charset=utf-8')->withHeader('Cache-Control', 'public, max-age=300');
    }

    private function e(string $text): string
    {
        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
