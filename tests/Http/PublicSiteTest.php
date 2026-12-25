<?php

declare(strict_types=1);

namespace Tests\Http;

use App\Common\Auth\CurrentUser;
use App\Common\Auth\Users;
use App\Common\Cache\PageCache;
use App\Common\Clock;
use App\Newsroom\Articles\Articles;
use App\Newsroom\Briefs\Briefs;
use App\Newsroom\FrontPage;
use App\Newsroom\Sections\Sections;
use App\Newsroom\Taxonomy\Authors;
use App\Newsroom\Workflow;
use Tests\Support\AppTestCase;
use Tests\Support\Publishes;

/** T050, T052, T053, T033 (US1) : pages publiques, visibilité, cache HTML et avis de dépublication. */
final class PublicSiteTest extends AppTestCase
{
    use Publishes;

    private CurrentUser $rc;
    private int $eco;
    private int $agri;
    private string $cacheDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cacheDir = sys_get_temp_dir() . '/dds-cache-' . bin2hex(random_bytes(4));
        $this->configure(['PAGE_CACHE_DIR' => $this->cacheDir]);
        $this->rc = $this->service(Users::class)->current($this->makeUser(['redacteur_en_chef']));
        $sections = $this->service(Sections::class);
        $this->eco = $sections->create($this->rc, ['name_fr' => 'Économie', 'name_en' => 'Economy']);
        $this->agri = $sections->create($this->rc, ['name_fr' => 'Agriculture', 'name_en' => 'Farming', 'parent_id' => $this->eco]);
    }

    protected function tearDown(): void
    {
        $this->service(PageCache::class)->clear();
        @rmdir($this->cacheDir);
        parent::tearDown();
    }

    // Scénario 1 : la page article

    public function testArticlePageShowsEverythingAReaderNeeds(): void
    {
        $id = $this->publishedIn($this->agri, 'Le prix du coton', 'Cotton prices');
        $author = $this->service(Authors::class)->create($this->rc, ['name' => 'Aïssatou Bello']);
        $this->service(Authors::class)->setForArticle($id, [$author]);

        $response = $this->get('/economie/le-prix-du-coton');
        self::assertSame(200, $response->getStatusCode());
        $html = $this->body($response);
        foreach (['<h1 class="headline">Le prix du coton</h1>', 'Chapeau', 'Aïssatou Bello', 'Publié le', 'min de lecture', 'href="/economie/agriculture"'] as $needle) {
            self::assertStringContainsString($needle, $html);
        }
        self::assertStringContainsString('hreflang="en" href="http', $html);
        self::assertStringContainsString('/en/economy/cotton-prices"', $html, 'page équivalente en anglais');
        self::assertSame('', $response->getHeaderLine('Set-Cookie'));

        $en = $this->body($this->get('/en/economy/cotton-prices'));
        self::assertStringContainsString('Cotton prices', $en);
        self::assertStringContainsString('min read', $en);
    }

    // Scénario 3 : non publié, programmé, dépublié

    public function testUnpublishedArticlesAreInvisible(): void
    {
        $articles = $this->service(Articles::class);
        $draft = $articles->create($this->rc, $this->eco);
        $articles->save($this->rc, $draft, 'fr', ['title' => 'Brouillon secret'], false);
        self::assertSame(404, $this->get('/economie/brouillon-secret')->getStatusCode());

        $id = $this->publishedIn($this->eco, 'Le prix du coton', 'Cotton prices');
        $this->service(Workflow::class)->unpublish($this->rc, $id, 'Chiffres erronés', 'Cet article a été retiré par la rédaction.', 'This article was withdrawn by the newsroom.');
        $gone = $this->get('/economie/le-prix-du-coton');
        self::assertSame(410, $gone->getStatusCode(), 'T033 : un avis au lieu d’une erreur');
        self::assertStringContainsString('Cet article a été retiré par la rédaction.', $this->body($gone));
        self::assertStringNotContainsString('Chapeau', $this->body($gone));
        self::assertStringContainsString('This article was withdrawn', $this->body($this->get('/en/economy/cotton-prices')));
        self::assertStringNotContainsString('Le prix du coton</a>', $this->body($this->get('/economie')));
    }

    public function testScheduledArticleIsInvisibleUntilItsTime(): void
    {
        $clock = $this->service(Clock::class);
        $clock->freeze('2027-01-10 08:00:00');
        $id = $this->publishedIn($this->eco, 'Déjà publié', 'Already out');
        $articles = $this->service(Articles::class);
        $workflow = $this->service(Workflow::class);
        $users = $this->service(Users::class);
        $j = $users->current($this->makeUser(['journaliste'], sections: [$this->eco]));
        $sr = $users->current($this->makeUser(['secretaire_redaction']));
        $next = $articles->create($j, $this->eco);
        foreach (['fr' => 'Demain matin', 'en' => 'Tomorrow morning'] as $lang => $title) {
            $articles->save($j, $next, $lang, ['title' => $title, 'lede' => 'Chapeau', 'blocks' => ['blocks' => [['id' => 'p', 'type' => 'paragraph', 'data' => ['text' => 'Texte']]]]], false);
        }
        $articles->release($j, $next);
        $workflow->propose($j, $next);
        $workflow->startReview($sr, $next);
        $workflow->markReviewed($sr, $next, 'fr');
        $workflow->markReviewed($sr, $next, 'en');
        $workflow->validate($sr, $next);
        $workflow->schedule($this->rc, $next, '2027-01-10 09:00:00'); // UTC, 10:00 à Maroua

        self::assertSame(404, $this->get('/economie/demain-matin')->getStatusCode());
        $clock->freeze('2027-01-10 09:01:00'); // 10:01 à Maroua
        $workflow->publishDue();
        self::assertSame(200, $this->get('/economie/demain-matin')->getStatusCode());
        self::assertNotEmpty($id);
    }

    // Scénario 4 : la rubrique

    public function testSectionListsNewestFirstWithPagesAndSubsectionFilter(): void
    {
        $clock = $this->service(Clock::class);
        foreach (range(1, 22) as $n) {
            $clock->freeze(sprintf('2027-01-%02d 08:00:00', $n));
            $this->publishedIn($n % 2 ? $this->agri : $this->eco, "Article numéro $n", "Story number $n");
        }

        $page1 = $this->body($this->get('/economie'));
        self::assertLessThan(strpos($page1, 'Article numéro 21<'), strpos($page1, 'Article numéro 22<'), 'le plus récent d’abord');
        self::assertStringNotContainsString('Article numéro 2<', $page1, '20 par page');
        self::assertStringContainsString('href="/economie?page=2"', $page1);
        self::assertStringContainsString('href="/economie/agriculture"', $page1, 'filtre par sous-rubrique');
        self::assertStringContainsString('Article numéro 2<', $this->body($this->get('/economie?page=2')));

        $agri = $this->body($this->get('/economie/agriculture'));
        self::assertStringContainsString('Article numéro 21<', $agri);
        self::assertStringNotContainsString('Article numéro 22<', $agri);
        self::assertStringContainsString('Story number 21<', $this->body($this->get('/en/economy/farming')));
        self::assertSame(404, $this->get('/inconnue')->getStatusCode());
        self::assertSame(404, $this->get('/economie/inconnue')->getStatusCode());
    }

    // T053 : cache HTML et invalidation ciblée

    public function testPagesAreCachedAndInvalidatedOnChange(): void
    {
        $cache = $this->service(PageCache::class);
        $id = $this->publishedIn($this->eco, 'Le prix du coton', 'Cotton prices');

        $this->get('/economie/le-prix-du-coton');
        $this->get('/');
        $this->get('/en/');
        $this->get('/economie?page=2');
        self::assertFileExists($this->cacheDir . '/economie/le-prix-du-coton/index.html');
        self::assertFileExists($this->cacheDir . '/index.html');
        self::assertFileExists($this->cacheDir . '/en/index.html');
        self::assertFileDoesNotExist($this->cacheDir . '/economie/index.html', 'avec paramètres : pas de cache');

        // Correction d'un article publié : sa page et l'accueil se régénèrent, pas les autres
        $this->get('/fil-info');
        $this->service(FrontPage::class)->compose($this->rc, [['article_id' => $id]]);
        self::assertFileDoesNotExist($this->cacheDir . '/index.html', 'la une a changé');
        self::assertFileExists($this->cacheDir . '/fil-info/index.html');

        $this->get('/');
        $this->get('/en/');
        $this->get('/economie/le-prix-du-coton');
        $sr = $this->service(Users::class)->current($this->makeUser(['secretaire_redaction']));
        $this->service(Articles::class)->save($sr, $id, 'fr', ['lede' => 'Chapeau corrigé'], false);
        self::assertFileDoesNotExist($this->cacheDir . '/economie/le-prix-du-coton/index.html');
        self::assertFileExists($this->cacheDir . '/en/index.html', 'seule la langue modifiée se régénère');
        self::assertFileDoesNotExist($this->cacheDir . '/index.html');

        // Une brève publiée régénère l'accueil et le fil
        $this->get('/');
        $briefs = $this->service(Briefs::class);
        $brief = $briefs->create($sr, ['text_fr' => 'Pont rouvert.', 'text_en' => 'Bridge open.', 'source' => 'Préfecture']);
        $briefs->publish($sr, $brief);
        self::assertFileDoesNotExist($this->cacheDir . '/index.html');
        self::assertFileDoesNotExist($this->cacheDir . '/fil-info/index.html');

        // Le back-office et les visiteurs connectés ne sont jamais mis en cache
        $this->loginAs($this->rc->id);
        $this->get('/economie/le-prix-du-coton');
        self::assertFileDoesNotExist($this->cacheDir . '/economie/le-prix-du-coton/index.html');
        self::assertFileDoesNotExist($this->cacheDir . '/redaction/articles/index.html');
        self::assertNotNull($cache);
    }
}
