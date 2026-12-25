<?php

declare(strict_types=1);

namespace Tests\Http;

use App\Common\Auth\CurrentUser;
use App\Common\Auth\Users;
use App\Common\Clock;
use App\Newsroom\Articles\ArticleRefused;
use App\Newsroom\Articles\Articles;
use App\Newsroom\FrontPage;
use App\Newsroom\Sections\Sections;
use App\Newsroom\Taxonomy\Authors;
use App\Newsroom\Taxonomy\Dossiers;
use App\Newsroom\Taxonomy\Tags;
use Tests\Support\AppTestCase;
use Tests\Support\Publishes;

/** T040–T042 (US4) : la une, les dossiers, les pages d'auteur et de mot-clé. */
final class FrontPageTest extends AppTestCase
{
    use Publishes;

    private CurrentUser $rc;
    private CurrentUser $sr;
    private int $section;

    protected function setUp(): void
    {
        parent::setUp();
        $users = $this->service(Users::class);
        $this->rc = $users->current($this->makeUser(['redacteur_en_chef']));
        $this->sr = $users->current($this->makeUser(['secretaire_redaction']));
        $this->section = $this->service(Sections::class)->create($this->rc, ['name_fr' => 'Économie', 'name_en' => 'Economy']);
    }

    // Scénario 1 : la une se réordonne sans republier

    public function testChiefEditorReordersTheFrontPageWithoutRepublishing(): void
    {
        $a = $this->publishedIn($this->section, 'Le prix du coton', 'Cotton prices');
        $b = $this->publishedIn($this->section, 'La route Maroua-Mora', 'The Maroua-Mora road');
        $front = $this->service(FrontPage::class);
        $publishedAt = $this->service(Articles::class)->find($a)['published_at'];

        $front->compose($this->rc, [['article_id' => $b], ['article_id' => $a]]);
        $home = $this->body($this->get('/'));
        self::assertLessThan(strpos($home, 'Le prix du coton'), strpos($home, 'La route Maroua-Mora'));
        self::assertStringContainsString('href="/economie/le-prix-du-coton"', $home);
        self::assertStringContainsString('Cotton prices', $this->body($this->get('/en/')));

        $front->compose($this->rc, [['article_id' => $a], ['article_id' => $b]]);
        $home = $this->body($this->get('/'));
        self::assertLessThan(strpos($home, 'La route Maroua-Mora'), strpos($home, 'Le prix du coton'));
        self::assertSame($publishedAt, $this->service(Articles::class)->find($a)['published_at'], 'aucune republication');
    }

    public function testFrontPageRules(): void
    {
        $a = $this->publishedIn($this->section, 'Le prix du coton', 'Cotton prices');
        $front = $this->service(FrontPage::class);
        $this->refused(fn () => $front->compose($this->sr, [['article_id' => $a]]), 403);

        $draft = $this->service(Articles::class)->create($this->rc, $this->section);
        $this->refused(fn () => $front->compose($this->rc, [['article_id' => $draft]]));

        // Période d'affichage : l'article quitte la une à la fin de la période
        $clock = $this->service(Clock::class);
        $clock->freeze('2027-01-10 08:00:00');
        $front->compose($this->rc, [['article_id' => $a, 'show_until' => '2027-01-10 12:00']]);
        self::assertSame([$a], array_column($front->current('fr'), 'id'));
        $clock->freeze('2027-01-10 12:30:00'); // 12:00 à Maroua = 11:00 UTC
        self::assertSame([], $front->current('fr'));

        // Un article dépublié quitte la une
        $clock->freeze('2027-01-10 08:00:00');
        $front->compose($this->rc, [['article_id' => $a]]);
        $this->service(\App\Newsroom\Workflow::class)->unpublish($this->rc, $a, 'Erreur de chiffres', 'Article retiré.', 'Article withdrawn.');
        self::assertSame([], $front->current('fr'));

        $this->loginAs($this->sr->id);
        self::assertSame(403, $this->get('/redaction/une')->getStatusCode());
        $this->loginAs($this->rc->id);
        self::assertSame(200, $this->get('/redaction/une')->getStatusCode());
    }

    public function testFrontPageIsComposedFromTheBackOffice(): void
    {
        $a = $this->publishedIn($this->section, 'Le prix du coton', 'Cotton prices');
        $b = $this->publishedIn($this->section, 'La route Maroua-Mora', 'The Maroua-Mora road');
        $this->loginAs($this->rc->id);

        $page = $this->body($this->get('/redaction/une'));
        self::assertStringContainsString('Le prix du coton', $page, 'les articles publiés sont proposés');

        $this->assertRedirect('/redaction/une', $this->submit('/redaction/une', ['article_id' => [$b, $a], 'show_from' => ['', ''], 'show_until' => ['', '']]));
        self::assertSame([$b, $a], array_column($this->service(FrontPage::class)->current('fr'), 'id'));
        self::assertNotEmpty($this->audit('une.composition'));
    }

    // Scénario 4 : dossier

    public function testDossierHasItsPageAndAppearsInItsSection(): void
    {
        $a = $this->publishedIn($this->section, 'Le prix du coton', 'Cotton prices');
        $b = $this->publishedIn($this->section, 'La Sodecoton recrute', 'Sodecoton is hiring');
        $draft = $this->service(Articles::class)->create($this->rc, $this->section);
        $dossiers = $this->service(Dossiers::class);

        $id = $dossiers->create($this->sr, ['title_fr' => 'La campagne cotonnière', 'title_en' => 'The cotton season', 'intro_fr' => 'Tout sur la récolte.', 'intro_en' => 'All about the harvest.', 'section_id' => $this->section]);
        $dossiers->setArticles($this->sr, $id, [$b, $a, $draft]);

        $page = $this->get('/dossier/la-campagne-cotonniere');
        self::assertSame(200, $page->getStatusCode());
        $html = $this->body($page);
        self::assertStringContainsString('Tout sur la récolte.', $html);
        self::assertLessThan(strpos($html, 'Le prix du coton'), strpos($html, 'La Sodecoton recrute'), 'ordre choisi');
        self::assertStringContainsString('Sodecoton is hiring', $this->body($this->get('/en/file/the-cotton-season')));
        self::assertSame(['La campagne cotonnière'], array_column($dossiers->forSection($this->section, 'fr'), 'title'));

        $dossiers->update($this->sr, $id, ['visible' => '0'] + $dossiers->find($id));
        self::assertSame(404, $this->get('/dossier/la-campagne-cotonniere')->getStatusCode());
        $journaliste = $this->service(Users::class)->current($this->makeUser(['journaliste']));
        $this->refused(fn () => $dossiers->create($journaliste, ['title_fr' => 'X', 'title_en' => 'X']), 403);
    }

    // Scénario 5 : page d'auteur

    public function testAuthorPageShowsBioAndArticles(): void
    {
        $a = $this->publishedIn($this->section, 'Le prix du coton', 'Cotton prices');
        $authors = $this->service(Authors::class);
        $id = $authors->create($this->sr, ['name' => 'Aïssatou Bello', 'title_fr' => 'Correspondante à Garoua', 'title_en' => 'Garoua correspondent', 'bio_fr' => 'Elle couvre l’agriculture.', 'bio_en' => 'She covers farming.']);
        $authors->setForArticle($a, [$id]);

        $html = $this->body($this->get('/auteur/aissatou-bello'));
        self::assertStringContainsString('Correspondante à Garoua', $html);
        self::assertStringContainsString('Elle couvre l’agriculture.', $html);
        self::assertStringContainsString('Le prix du coton', $html);
        self::assertStringContainsString('She covers farming.', $this->body($this->get('/en/author/aissatou-bello')));
        self::assertSame(404, $this->get('/auteur/inconnu')->getStatusCode());

        $articles = $this->service(Articles::class);
        $page = $this->service(\App\Public\ArticlePage::class)->build($articles->find($a), $articles->translation($a, 'fr'), 'fr');
        self::assertSame([['name' => 'Aïssatou Bello', 'url' => '/auteur/aissatou-bello']], $page['authors']);
    }

    public function testTagPageListsPublishedArticles(): void
    {
        $a = $this->publishedIn($this->section, 'Le prix du coton', 'Cotton prices');
        $tags = $this->service(Tags::class);
        $tags->setForArticle($a, $tags->ensure(['Coton']));

        self::assertStringContainsString('Le prix du coton', $this->body($this->get('/tag/coton')));
        self::assertSame(404, $this->get('/tag/inconnu')->getStatusCode());
    }

    // Éditeur : mots-clés et auteurs dans les réglages de l'article

    public function testEditorSetsTagsAndAuthors(): void
    {
        $author = $this->service(Authors::class)->create($this->sr, ['name' => 'Aïssatou Bello']);
        $journaliste = $this->service(Users::class)->current($this->makeUser(['journaliste'], sections: [$this->section]));
        $id = $this->service(Articles::class)->create($journaliste, $this->section);
        $this->loginAs($journaliste->id);

        $response = $this->submit("/redaction/articles/$id/enregistrer", ['lang' => 'fr', 'autosave' => '0', 'tags' => 'Coton, Sodecoton, coton', 'author_ids' => [(string) $author]]);
        self::assertSame(200, $response->getStatusCode(), $this->body($response));
        self::assertSame(['Coton', 'Sodecoton'], array_column($this->service(Tags::class)->forArticle($id), 'name_fr'));
        self::assertSame(['Aïssatou Bello'], array_column($this->service(Authors::class)->forArticle($id), 'name'));
        self::assertStringContainsString('Coton, Sodecoton', $this->body($this->get("/redaction/articles/$id")));

        $other = $this->service(Users::class)->current($this->makeUser(['journaliste'], sections: [$this->makeSection('Sport', 'Sport')]));
        $this->loginAs($other->id);
        $refused = $this->submit("/redaction/articles/$id/enregistrer", ['lang' => 'fr', 'tags' => 'Intrus']);
        self::assertSame(403, $refused->getStatusCode());
        self::assertSame(['Coton', 'Sodecoton'], array_column($this->service(Tags::class)->forArticle($id), 'name_fr'));
    }

    public function testDossiersAndAuthorsScreens(): void
    {
        $this->loginAs($this->sr->id);
        self::assertSame(200, $this->get('/redaction/dossiers')->getStatusCode());
        self::assertSame(200, $this->get('/redaction/auteurs')->getStatusCode());
        $this->assertRedirect('/redaction/auteurs', $this->submit('/redaction/auteurs', ['name' => 'Moussa Hamadou', 'title_fr' => 'Journaliste', 'title_en' => 'Reporter']));
        self::assertStringContainsString('Moussa Hamadou', $this->body($this->get('/redaction/auteurs')));
        $this->assertRedirect('/redaction/dossiers', $this->submit('/redaction/dossiers', ['title_fr' => 'Élections 2027', 'title_en' => '2027 elections']));
        self::assertStringContainsString('Élections 2027', $this->body($this->get('/redaction/dossiers')));
    }

    private function refused(callable $action, int $code = 422): void
    {
        try {
            $action();
            self::fail('Action acceptée');
        } catch (ArticleRefused $e) {
            self::assertSame($code, $e->getCode(), $e->getMessage());
        }
    }
}
