<?php

declare(strict_types=1);

namespace Tests\Http;

use App\Common\Auth\CurrentUser;
use App\Common\Auth\Users;
use App\Newsroom\Articles\ArticleRefused;
use App\Newsroom\Articles\Articles;
use App\Newsroom\Sections\Sections;
use App\Newsroom\Taxonomy\Tags;
use App\Public\Redirects;
use Tests\Support\AppTestCase;
use Tests\Support\Publishes;

/** T039 (US4) : 2 niveaux au plus, redirection au déplacement ou au renommage, fusion des mots-clés (FR-021). */
final class SectionsTest extends AppTestCase
{
    use Publishes;

    private CurrentUser $rc;
    private Sections $sections;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rc = $this->service(Users::class)->current($this->makeUser(['redacteur_en_chef']));
        $this->sections = $this->service(Sections::class);
    }

    public function testLaunchSectionsAreSeededInMenuOrder(): void
    {
        $this->sections->seed();
        $this->sections->seed(); // sans doublon

        $tree = $this->sections->tree();
        self::assertSame(['Politique', 'Économie', 'Société', 'Régions', 'International', 'Sport', 'Culture', 'Tech', 'Opinions'], array_column($tree, 'name_fr'));
        self::assertSame(['Agriculture', 'Entreprises', 'Finances publiques', 'Emploi', 'Innovation'], array_column($tree[1]['children'], 'name_fr'));
        self::assertSame(['Grand Nord'], array_column($tree[3]['children'], 'name_fr'));
        self::assertSame('economy', $tree[1]['slug_en']);
        self::assertSame('grand-nord', $tree[3]['children'][0]['slug_fr']);
    }

    // Scénario 2 : sous-rubrique, 2 niveaux au plus

    public function testSubsectionsHaveTwoLevelsAtMost(): void
    {
        $eco = $this->sections->create($this->rc, ['name_fr' => 'Économie', 'name_en' => 'Economy']);
        $agri = $this->sections->create($this->rc, ['name_fr' => 'Agriculture', 'name_en' => 'Farming', 'parent_id' => $eco]);

        self::assertSame('/economie/agriculture', $this->sections->url($agri, 'fr'));
        self::assertSame('/en/economy/farming', $this->sections->url($agri, 'en'));

        $this->refused(fn () => $this->sections->create($this->rc, ['name_fr' => 'Coton', 'name_en' => 'Cotton', 'parent_id' => $agri]));
        $other = $this->sections->create($this->rc, ['name_fr' => 'Régions', 'name_en' => 'Regions']);
        $this->refused(fn () => $this->sections->update($this->rc, $eco, ['parent_id' => $other]), 'une rubrique qui a des sous-rubriques reste au premier niveau');
        $this->refused(fn () => $this->sections->create($this->rc, ['name_fr' => 'Agriculture', 'name_en' => 'Agri', 'parent_id' => $eco]), 'adresse déjà prise');
    }

    public function testOnlyTheChiefEditorManagesSections(): void
    {
        $sr = $this->service(Users::class)->current($this->makeUser(['secretaire_redaction']));
        $this->refused(fn () => $this->sections->create($sr, ['name_fr' => 'Santé', 'name_en' => 'Health']), code: 403);

        $this->loginAs($sr->id);
        self::assertSame(403, $this->get('/redaction/rubriques')->getStatusCode());
        $this->loginAs($this->rc->id);
        self::assertSame(200, $this->get('/redaction/rubriques')->getStatusCode());
    }

    // Scénario 3 : ordre et visibilité du menu

    public function testMenuFollowsOrderAndVisibility(): void
    {
        $a = $this->sections->create($this->rc, ['name_fr' => 'Politique', 'name_en' => 'Politics']);
        $b = $this->sections->create($this->rc, ['name_fr' => 'Sport', 'name_en' => 'Sport']);
        $c = $this->sections->create($this->rc, ['name_fr' => 'Culture', 'name_en' => 'Culture']);
        $this->sections->reorder($this->rc, [$c, $a, $b]);
        $this->sections->update($this->rc, $b, ['visible' => '0']);

        $menu = $this->body($this->get('/'));
        self::assertLessThan(strpos($menu, '>Politique<'), strpos($menu, '>Culture<'));
        self::assertStringNotContainsString('>Sport<', $menu);
        self::assertStringContainsString('>Culture<', $this->body($this->get('/en/')));
    }

    // Sous-rubrique déplacée ou renommée : les anciennes adresses redirigent

    public function testRenamingOrMovingRedirectsOldAddresses(): void
    {
        $eco = $this->sections->create($this->rc, ['name_fr' => 'Économie', 'name_en' => 'Economy']);
        $regions = $this->sections->create($this->rc, ['name_fr' => 'Régions', 'name_en' => 'Regions']);
        $agri = $this->sections->create($this->rc, ['name_fr' => 'Agriculture', 'name_en' => 'Farming', 'parent_id' => $eco]);
        $article = $this->publishedIn($agri, 'Récolte du coton', 'Cotton harvest');

        $this->sections->update($this->rc, $agri, ['parent_id' => $regions]);
        $redirects = $this->service(Redirects::class);
        self::assertSame('/regions/agriculture', $redirects->find('/economie/agriculture'));
        self::assertSame('/regions/recolte-du-coton', $redirects->find('/economie/recolte-du-coton'), 'adresse de l’article sous sa rubrique de premier niveau');
        self::assertSame('/en/regions/cotton-harvest', $redirects->find('/en/economy/cotton-harvest'));

        $this->sections->update($this->rc, $regions, ['slug_fr' => 'grand-nord']);
        self::assertSame('/grand-nord/recolte-du-coton', $redirects->find('/economie/recolte-du-coton'), 'pas de chaîne de redirections');
        self::assertSame('/grand-nord/recolte-du-coton', $redirects->find('/regions/recolte-du-coton'));

        $response = $this->get('/economie/recolte-du-coton');
        self::assertSame(301, $response->getStatusCode());
        self::assertSame('/grand-nord/recolte-du-coton', $response->getHeaderLine('Location'));
        self::assertNotEmpty($article);
    }

    public function testChangingTheSlugOfAPublishedArticleRedirects(): void
    {
        $section = $this->sections->create($this->rc, ['name_fr' => 'Politique', 'name_en' => 'Politics']);
        $id = $this->publishedIn($section, 'Budget voté', 'Budget passed');
        $sr = $this->service(Users::class)->current($this->makeUser(['secretaire_redaction']));

        $this->service(Articles::class)->save($sr, $id, 'fr', ['title' => 'Budget 2027 voté'], false);
        self::assertSame('budget-vote', $this->service(Articles::class)->translation($id, 'fr')['slug'], 'après publication, l’adresse ne suit plus le titre');

        $this->service(Articles::class)->save($sr, $id, 'fr', ['slug' => 'budget-2027-vote'], false);
        self::assertSame('/politique/budget-2027-vote', $this->service(Redirects::class)->find('/politique/budget-vote'));
    }

    // Scénario 6 : mot-clé renommé ou fusionné

    public function testRenamedOrMergedTagsRedirect(): void
    {
        $tags = $this->service(Tags::class);
        [$crue] = $tags->ensure(['Crue du Logone']);
        [$inond] = $tags->ensure(['Inondations']);
        self::assertSame([$crue], $tags->ensure(['crue du logone']), 'pas de doublon à la casse près');

        $tags->rename($this->rc, $crue, ['name_fr' => 'Crues du Logone', 'name_en' => 'Logone floods']);
        self::assertSame('/tag/crues-du-logone', $this->service(Redirects::class)->find('/tag/crue-du-logone'));

        $section = $this->sections->create($this->rc, ['name_fr' => 'Société', 'name_en' => 'Society']);
        $article = $this->publishedIn($section, 'La crue', 'The flood');
        $tags->setForArticle($article, [$crue]);
        $tags->merge($this->rc, $crue, $inond);

        self::assertNull($tags->find($crue));
        self::assertSame([$inond], array_map('intval', array_column($tags->forArticle($article), 'id')));
        self::assertSame('/tag/inondations', $this->service(Redirects::class)->find('/tag/crues-du-logone'));
        self::assertSame('/en/tag/inondations', $this->service(Redirects::class)->find('/en/tag/logone-floods'));
    }

    // Outils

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
