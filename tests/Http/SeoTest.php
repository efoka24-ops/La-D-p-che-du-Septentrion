<?php

declare(strict_types=1);

namespace Tests\Http;

use App\Common\Auth\Users;
use App\Common\Clock;
use App\Newsroom\Articles\Articles;
use App\Newsroom\Sections\Sections;
use App\Public\Redirects;
use Tests\Support\AppTestCase;
use Tests\Support\Publishes;

/** T059 (US8, FR-008, SC-008) : partage, NewsArticle, plans de site et RSS par langue, redirections. */
final class SeoTest extends AppTestCase
{
    use Publishes;

    private int $section;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configure(['APP_URL' => 'https://ladepeche.exemple.test']);
        $rc = $this->service(Users::class)->current($this->makeUser(['redacteur_en_chef']));
        $this->section = $this->service(Sections::class)->create($rc, ['name_fr' => 'Économie', 'name_en' => 'Economy']);
        $this->service(Clock::class)->freeze('2027-01-10 08:00:00');
    }

    // Scénario 1 : partage sur WhatsApp, Facebook ou X

    public function testArticleHasShareTagsAndNewsArticleData(): void
    {
        $this->publishedIn($this->section, 'Le prix du coton', 'Cotton prices');
        $html = $this->body($this->get('/economie/le-prix-du-coton'));

        self::assertStringContainsString('<meta property="og:title" content="Le prix du coton">', $html);
        self::assertStringContainsString('<meta property="og:description" content="Chapeau">', $html);
        self::assertStringContainsString('<meta property="og:type" content="article">', $html);
        self::assertStringContainsString('<meta property="og:url" content="https://ladepeche.exemple.test/economie/le-prix-du-coton">', $html);
        self::assertStringContainsString('<meta property="og:locale" content="fr_FR">', $html);
        self::assertStringContainsString('<meta property="og:image" content="https://ladepeche.exemple.test/assets/img/partage.png">', $html, 'image par défaut sans image principale');
        self::assertStringContainsString('<meta name="twitter:card" content="summary_large_image">', $html);
        self::assertStringContainsString('<meta property="article:published_time" content="2027-01-10T08:00:00+00:00">', $html);

        self::assertMatchesRegularExpression('#<script type="application/ld\+json">(.+?)</script>#s', $html);
        preg_match('#<script type="application/ld\+json">(.+?)</script>#s', $html, $m);
        $data = json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('NewsArticle', $data['@type']);
        self::assertSame('Le prix du coton', $data['headline']);
        self::assertSame('fr', $data['inLanguage']);
        self::assertSame('2027-01-10T08:00:00+00:00', $data['datePublished']);
        self::assertSame('La Dépêche du Septentrion', $data['publisher']['name']);
        self::assertSame('https://ladepeche.exemple.test/economie/le-prix-du-coton', $data['mainEntityOfPage']);
        self::assertNotEmpty($data['author']);

        $en = $this->body($this->get('/en/economy/cotton-prices'));
        self::assertStringContainsString('<meta property="og:locale" content="en_GB">', $en);
        self::assertStringContainsString('"inLanguage":"en"', $en);
    }

    // Scénario 2 : plan de site d'actualité et RSS, mis à jour à la publication

    public function testNewArticleAppearsInNewsSitemapAndRss(): void
    {
        $news = $this->get('/sitemap-news.xml');
        self::assertSame(200, $news->getStatusCode());
        self::assertStringContainsString('application/xml', $news->getHeaderLine('Content-Type'));
        self::assertStringNotContainsString('<url>', $this->body($news));

        $this->publishedIn($this->section, 'Le prix du coton', 'Cotton prices');
        $news = $this->body($this->get('/sitemap-news.xml'));
        self::assertStringContainsString('<loc>https://ladepeche.exemple.test/economie/le-prix-du-coton</loc>', $news);
        self::assertStringContainsString('<news:language>fr</news:language>', $news);
        self::assertStringContainsString('<news:title>Le prix du coton</news:title>', $news);
        self::assertStringContainsString('<loc>https://ladepeche.exemple.test/en/economy/cotton-prices</loc>', $this->body($this->get('/en/sitemap-news.xml')));

        // Plus de 2 jours : sort du plan d'actualité, reste dans le plan général
        $this->service(Clock::class)->freeze('2027-01-13 08:00:00');
        self::assertStringNotContainsString('le-prix-du-coton', $this->body($this->get('/sitemap-news.xml')));
        $sitemap = $this->body($this->get('/sitemap.xml'));
        self::assertStringContainsString('<loc>https://ladepeche.exemple.test/economie/le-prix-du-coton</loc>', $sitemap);
        self::assertStringContainsString('<xhtml:link rel="alternate" hreflang="en" href="https://ladepeche.exemple.test/en/economy/cotton-prices"/>', $sitemap);
        self::assertStringContainsString('<loc>https://ladepeche.exemple.test/economie</loc>', $sitemap);

        $rss = $this->get('/rss.xml');
        self::assertStringContainsString('application/rss+xml', $rss->getHeaderLine('Content-Type'));
        self::assertStringContainsString('<title>Le prix du coton</title>', $this->body($rss));
        self::assertStringContainsString('<language>fr</language>', $this->body($rss));
        self::assertStringContainsString('<title>Cotton prices</title>', $this->body($this->get('/en/rss.xml')));

        $robots = $this->body($this->get('/robots.txt'));
        self::assertStringContainsString('Sitemap: https://ladepeche.exemple.test/sitemap.xml', $robots);
        self::assertStringContainsString('Disallow: /redaction/', $robots);
    }

    public function testUnpublishedArticlesAreNotListed(): void
    {
        $draft = $this->service(Articles::class)->create($this->service(Users::class)->current($this->makeUser(['redacteur_en_chef'])), $this->section);
        $this->pdo->exec("UPDATE article_translations SET title = 'Secret', slug = 'secret' WHERE article_id = $draft");
        foreach (['/sitemap.xml', '/sitemap-news.xml', '/rss.xml'] as $path) {
            self::assertStringNotContainsString('secret', $this->body($this->get($path)), $path);
        }
    }

    // Scénario 3 : titre modifié après publication

    public function testTitleChangeKeepsOldAddressWorking(): void
    {
        $id = $this->publishedIn($this->section, 'Le prix du coton', 'Cotton prices');
        $sr = $this->service(Users::class)->current($this->makeUser(['secretaire_redaction']));
        $articles = $this->service(Articles::class);
        $articles->save($sr, $id, 'fr', ['title' => 'Le prix du coton baisse', 'slug' => 'le-prix-du-coton-baisse'], false);

        $old = $this->get('/economie/le-prix-du-coton');
        self::assertSame(301, $old->getStatusCode());
        self::assertSame('/economie/le-prix-du-coton-baisse', $old->getHeaderLine('Location'));
        self::assertSame('/economie/le-prix-du-coton-baisse', $this->service(Redirects::class)->find('/economie/le-prix-du-coton'));
    }
}
