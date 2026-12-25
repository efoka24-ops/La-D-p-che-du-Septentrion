<?php

declare(strict_types=1);

namespace Tests\Http;

use App\Common\Auth\Users;
use App\Common\Clock;
use App\Newsroom\Articles\Articles;
use App\Newsroom\Sections\Sections;
use Tests\Support\AppTestCase;
use Tests\Support\Publishes;

/** T057 (US7, FR-007) : articles publiés, langue de la page, pertinence, période, mention « payant ». */
final class SearchTest extends AppTestCase
{
    use Publishes;

    private int $section;

    protected function setUp(): void
    {
        parent::setUp();
        $rc = $this->service(Users::class)->current($this->makeUser(['redacteur_en_chef']));
        $this->section = $this->service(Sections::class)->create($rc, ['name_fr' => 'Économie', 'name_en' => 'Economy']);
    }

    public function testFindsPublishedArticlesInThePageLanguage(): void
    {
        $clock = $this->service(Clock::class);
        $clock->freeze('2026-03-01 08:00:00');
        $old = $this->publishedIn($this->section, 'La Sodecoton annonce sa campagne', 'Sodecoton announces its season');
        $clock->freeze('2027-01-05 08:00:00');
        $body = $this->publishedIn($this->section, 'Les marchés de Garoua', 'Garoua markets');
        $chief = $this->service(Users::class)->current($this->makeUser(['redacteur_en_chef']));
        $this->service(Articles::class)->save($chief, $body, 'fr', ['blocks' => ['blocks' => [['id' => 'p', 'type' => 'paragraph', 'data' => ['text' => 'Le coton de la Sodecoton se vend bien.']]]]], false);
        $this->service(Articles::class)->release($chief, $body);
        $draft = $this->service(Articles::class)->create($chief, $this->section);
        $this->service(Articles::class)->save($chief, $draft, 'fr', ['title' => 'Sodecoton secret'], false);

        $response = $this->get('/recherche?q=sodecoton');
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame('', $response->getHeaderLine('Set-Cookie'));
        $html = $this->body($response);
        self::assertStringContainsString('La Sodecoton annonce sa campagne', $html, 'quelle que soit la date');
        self::assertStringContainsString('Les marchés de Garoua', $html, 'mot du texte');
        self::assertLessThan(strpos($html, 'Les marchés de Garoua'), strpos($html, 'La Sodecoton annonce'), 'titre plus pertinent que texte');
        self::assertStringNotContainsString('Sodecoton secret', $html, 'non publié');
        self::assertStringContainsString('2 résultats', $html);

        $en = $this->body($this->get('/en/search?q=sodecoton'));
        self::assertStringContainsString('Sodecoton announces its season', $en);
        self::assertStringNotContainsString('Garoua markets', $en, 'langue de la page : le texte anglais ne cite pas Sodecoton');

        $period = $this->body($this->get('/recherche?q=sodecoton&du=2027-01-01&au=2027-01-31'));
        self::assertStringNotContainsString('La Sodecoton annonce', $period);
        self::assertStringContainsString('Les marchés de Garoua', $period);
        self::assertNotEmpty($old);
    }

    public function testPaidArticlesAreMarked(): void
    {
        $id = $this->publishedIn($this->section, 'Enquête sur le coton', 'Cotton investigation');
        $this->pdo->exec("UPDATE articles SET paid = 1 WHERE id = $id");

        $html = $this->body($this->get('/recherche?q=coton'));
        self::assertStringContainsString('Enquête sur le coton', $html);
        self::assertStringContainsString('Chapeau', $html, 'titre et chapeau visibles');
        self::assertStringContainsString('payant', $html);
        self::assertStringContainsString('subscribers', $this->body($this->get('/en/search?q=cotton')));
    }

    public function testEmptyOrShortQuery(): void
    {
        $html = $this->body($this->get('/recherche'));
        self::assertStringContainsString('name="q"', $html);
        self::assertStringNotContainsString('résultat', $html);
        self::assertStringContainsString('au moins 2 caractères', $this->body($this->get('/recherche?q=a')));
        self::assertSame(200, $this->get('/recherche?q=%3Cscript%3E')->getStatusCode());
        self::assertStringNotContainsString('<script>', $this->body($this->get('/recherche?q=%3Cscript%3E')));
    }
}
