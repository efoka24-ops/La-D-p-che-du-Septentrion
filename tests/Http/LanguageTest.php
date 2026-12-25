<?php

declare(strict_types=1);

namespace Tests\Http;

use App\Common\Auth\CurrentUser;
use App\Common\Auth\Users;
use App\Newsroom\Articles\ArticleRefused;
use App\Newsroom\Articles\Articles;
use App\Newsroom\Briefs\Briefs;
use App\Newsroom\FrontPage;
use App\Newsroom\Sections\Sections;
use App\Newsroom\Workflow;
use Tests\Support\AppTestCase;
use Tests\Support\Publishes;

/** T048 (US17) : deux langues relues avant publication, adresses /en/, hreflang, aucun cookie de langue (FR-016, SC-011). */
final class LanguageTest extends AppTestCase
{
    use Publishes;

    private CurrentUser $rc;
    private CurrentUser $sr;
    private CurrentUser $journaliste;
    private int $section;

    protected function setUp(): void
    {
        parent::setUp();
        $users = $this->service(Users::class);
        $this->rc = $users->current($this->makeUser(['redacteur_en_chef']));
        $this->sr = $users->current($this->makeUser(['secretaire_redaction']));
        $this->section = $this->service(Sections::class)->create($this->rc, ['name_fr' => 'Économie', 'name_en' => 'Economy']);
        $this->journaliste = $users->current($this->makeUser(['journaliste'], sections: [$this->section]));
    }

    public function testPublicationNeedsBothLanguagesReviewed(): void
    {
        $articles = $this->service(Articles::class);
        $workflow = $this->service(Workflow::class);
        $id = $articles->create($this->journaliste, $this->section);
        $articles->save($this->journaliste, $id, 'fr', $this->content('Le prix du coton'), false);
        $articles->release($this->journaliste, $id);
        $workflow->propose($this->journaliste, $id);
        $workflow->startReview($this->sr, $id);
        $workflow->markReviewed($this->sr, $id, 'fr');

        $this->refused(fn () => $workflow->validateAndPublish($this->rc, $id), 'version anglaise absente');
        $this->refused(fn () => $workflow->markReviewed($this->sr, $id, 'en'), 'version anglaise incomplète');

        $articles->save($this->sr, $id, 'en', $this->content('Cotton prices'), false);
        $articles->release($this->sr, $id);
        $this->refused(fn () => $workflow->markReviewed($this->sr, $id, 'en'), 'le rédacteur de la langue ne la relit pas', 403);
        $this->refused(fn () => $workflow->validateAndPublish($this->rc, $id), 'anglais non relu');

        $workflow->markReviewed($this->rc, $id, 'en');
        $articles->save($this->journaliste, $id, 'fr', ['lede' => 'Chapeau modifié'], false);
        $articles->release($this->journaliste, $id);
        self::assertNull($articles->translation($id, 'fr')['reviewed_at'], 'toute modification efface la marque « relue »');
        self::assertNotNull($articles->translation($id, 'en')['reviewed_at'], 'l’autre langue reste relue');
        $workflow->markReviewed($this->sr, $id, 'fr');
        $workflow->validateAndPublish($this->rc, $id);
        self::assertSame('publie', $articles->find($id)['status']);
    }

    public function testBriefWithoutEnglishIsRefused(): void
    {
        $briefs = $this->service(Briefs::class);
        $id = $briefs->create($this->sr, ['text_fr' => 'Le pont de Mora est rouvert.', 'source' => 'Préfecture']);
        $this->refused(fn () => $briefs->publish($this->sr, $id));
    }

    public function testEnglishAddressesAndAlternates(): void
    {
        $id = $this->publishedIn($this->section, 'Le prix du coton', 'Cotton prices');
        $this->service(FrontPage::class)->compose($this->rc, [['article_id' => $id]]);

        $fr = $this->get('/');
        $en = $this->get('/en/');
        self::assertStringContainsString('<html lang="fr">', $this->body($fr));
        self::assertStringContainsString('<html lang="en">', $this->body($en));
        self::assertStringContainsString('href="/en/economy/cotton-prices"', $this->body($en));
        foreach ([$this->body($fr), $this->body($en)] as $html) {
            self::assertMatchesRegularExpression('#<link rel="alternate" hreflang="fr" href="[^"]*/"#', $html);
            self::assertMatchesRegularExpression('#<link rel="alternate" hreflang="en" href="[^"]*/en/"#', $html);
            self::assertStringContainsString('hreflang="x-default"', $html);
        }
        self::assertStringContainsString('href="/en/economy/"', $this->body($en), 'menu anglais');
    }

    public function testNoLanguageCookie(): void
    {
        foreach (['/', '/en/', '/fil-info', '/en/news-wire'] as $path) {
            $response = $this->get($path);
            self::assertSame(200, $response->getStatusCode(), $path);
            self::assertSame('', $response->getHeaderLine('Set-Cookie'), "aucun cookie sur $path");
        }
    }

    public function testLanguageSwitcherLeadsToTheEquivalentPage(): void
    {
        $html = $this->body($this->get('/fil-info'));
        self::assertStringContainsString('href="/en/news-wire" hreflang="en"', $html);
        self::assertStringContainsString('href="/fil-info" hreflang="fr"', $this->body($this->get('/en/news-wire')));
    }

    public function testDashboardShowsTranslationDelay(): void
    {
        $this->publishedIn($this->section, 'Le prix du coton', 'Cotton prices');
        $this->loginAs($this->rc->id);
        $html = $this->body($this->get('/redaction/tableau-de-bord'));
        self::assertStringContainsString('Délai de traduction', $html);
        self::assertStringContainsString('À relire', $html);
    }

    /** @return array<string, mixed> */
    private function content(string $title): array
    {
        return ['title' => $title, 'lede' => 'Chapeau', 'blocks' => ['blocks' => [['id' => 'p', 'type' => 'paragraph', 'data' => ['text' => 'Texte']]]]];
    }

    private function refused(callable $action, string $message = '', int $code = 422): void
    {
        try {
            $action();
            self::fail('Action acceptée : ' . $message);
        } catch (ArticleRefused $e) {
            self::assertSame($code, $e->getCode(), $e->getMessage());
        }
    }
}
