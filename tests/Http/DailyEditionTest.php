<?php

declare(strict_types=1);

namespace Tests\Http;

use App\Integrations\Pdf\DailyEdition;
use Tests\Support\AppTestCase;
use Tests\Support\Publishes;
use Tests\Support\Subscribers;

/**
 * T095 (US12, scénario 10, FR-019, SC-010) : PDF du jour produit à 6 h dans chaque langue : la une, les articles
 * de la veille par rubrique, l'éditorial et les brèves en dernière page ; 40 pages au plus ; réservé aux formules
 * qui l'incluent ; page d'absence les jours sans article.
 */
final class DailyEditionTest extends AppTestCase
{
    use Publishes;
    use Subscribers;

    private string $dir;
    private int $economie;
    private int $societe;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSubscribers();
        $this->dir = sys_get_temp_dir() . '/dds-editions-' . bin2hex(random_bytes(4));
        $this->configure(['EDITION_DIR' => $this->dir, 'EDITION_COMPRESS' => 'false']);
        $this->economie = $this->makeSection('Économie', 'Economy');
        $this->societe = $this->makeSection('Société', 'Society');
        $this->clock->freeze('2027-01-15 05:00:00'); // 6 h au Cameroun
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        @rmdir($this->dir);
        parent::tearDown();
    }

    public function testEditionContainsFrontPageYesterdaysArticlesEditorialAndBriefs(): void
    {
        $front = $this->publishedAt($this->economie, 'Le coton relance Garoua', 'Cotton revives Garoua', '2027-01-14 07:00:00');
        $this->publishedAt($this->societe, 'Rentree scolaire a Maroua', 'School year starts in Maroua', '2027-01-14 15:00:00');
        $editorial = $this->publishedAt($this->societe, 'Pour une route sure', 'For a safe road', '2027-01-14 18:00:00');
        $this->pdo->exec("UPDATE article_translations SET kicker = 'Éditorial' WHERE article_id = $editorial AND lang = 'fr'");
        $this->pdo->exec("UPDATE article_translations SET kicker = 'Editorial' WHERE article_id = $editorial AND lang = 'en'");
        $this->publishedAt($this->economie, 'Vieille histoire', 'Old story', '2027-01-13 10:00:00');
        $this->pdo->prepare('INSERT INTO front_slots (position, article_id, updated_by, updated_at) VALUES (1, ?, 1, ?)')->execute([$front, '2027-01-14 06:00:00']);
        $this->pdo->prepare(
            "INSERT INTO briefs (text_fr, text_en, source, status, published_at, created_by, created_at, updated_at) VALUES ('Coupure de courant a Mokolo', 'Power cut in Mokolo', 'ENEO', 'publie', '2027-01-14 12:00:00', 1, '2027-01-14 12:00:00', '2027-01-14 12:00:00')"
        )->execute();

        $result = $this->edition()->produce('2027-01-15', 'fr');
        self::assertSame('produite', $result['status']);
        self::assertGreaterThan(0, $result['pages']);
        self::assertLessThanOrEqual(40, $result['pages']);
        $pdf = (string) file_get_contents($this->dir . '/' . $result['file']);
        self::assertStringStartsWith('%PDF-1.4', $pdf);
        self::assertStringContainsString('Le coton relance Garoua', $pdf);
        self::assertStringContainsString('Rentree scolaire a Maroua', $pdf);
        self::assertStringContainsString('Pour une route sure', $pdf);
        self::assertStringContainsString('Coupure de courant a Mokolo', $pdf);
        self::assertStringNotContainsString('Vieille histoire', $pdf, 'seulement les articles de la veille');
        self::assertLessThan(strpos($pdf, 'Pour une route sure'), strpos($pdf, 'Rentree scolaire a Maroua'), 'éditorial en dernière page');
        self::assertLessThan(strpos($pdf, 'Coupure de courant a Mokolo'), strpos($pdf, 'Pour une route sure'), 'brèves après l’éditorial');

        $en = $this->edition()->produce('2027-01-15', 'en');
        $pdf = (string) file_get_contents($this->dir . '/' . $en['file']);
        self::assertStringContainsString('Cotton revives Garoua', $pdf);
        self::assertStringContainsString('Power cut in Mokolo', $pdf);
        self::assertSame(2, (int) $this->pdo->query("SELECT COUNT(*) FROM daily_editions WHERE status = 'produite'")->fetchColumn());
    }

    public function testFortyPagesAtMostWithinTheHostMemory(): void
    {
        $long = implode(' ', array_fill(0, 400, 'Le developpement agricole du Grand Nord avance.'));
        for ($i = 1; $i <= 60; $i++) {
            $id = $this->publishedAt($i % 2 ? $this->economie : $this->societe, "Article long $i", "Long story $i", '2027-01-14 10:00:00');
            $blocks = ['blocks' => [['id' => 'p', 'type' => 'paragraph', 'data' => ['text' => $long]]]];
            $this->pdo->prepare('UPDATE article_translations SET blocks = ? WHERE article_id = ?')->execute([json_encode($blocks), $id]);
        }
        $before = memory_get_usage();
        $result = $this->edition()->produce('2027-01-15', 'fr');
        self::assertSame('produite', $result['status']);
        self::assertLessThanOrEqual(40, $result['pages']);
        self::assertGreaterThan(30, $result['pages']);
        self::assertLessThan(48 * 1024 * 1024, memory_get_peak_usage() - $before, 'tient dans les 128 Mo de Camoo');
        self::assertStringContainsString('www.exemple.test', (string) file_get_contents($this->dir . '/' . $result['file']), 'renvoi vers le site pour la suite');
    }

    public function testDayWithoutArticleGivesAnAbsencePage(): void
    {
        $result = $this->edition()->produce('2027-01-15', 'fr');
        self::assertSame('vide', $result['status']);
        self::assertNull($result['file']);

        $reader = $this->makeReader('awa@exemple.cm');
        $this->paidSubscription($reader, 'integral');
        $this->loginReader($reader);
        $page = $this->get('/edition-du-jour');
        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString('Pas d’édition', $this->body($page));
    }

    public function testEditionIsReservedToPlansThatIncludeIt(): void
    {
        $this->publishedAt($this->economie, 'Le coton relance Garoua', 'Cotton revives Garoua', '2027-01-14 07:00:00');
        $this->edition()->produce('2027-01-15', 'fr');

        $anonymous = $this->get('/edition-du-jour');
        self::assertSame(200, $anonymous->getStatusCode());
        self::assertStringContainsString('Intégral', $this->body($anonymous), 'offre');
        self::assertSame(403, $this->get('/edition-du-jour/2027-01-15.pdf')->getStatusCode());

        $essentiel = $this->makeReader('awa@exemple.cm', '+237690000101');
        $this->paidSubscription($essentiel, 'essentiel');
        $this->loginReader($essentiel);
        self::assertSame(403, $this->get('/edition-du-jour/2027-01-15.pdf')->getStatusCode());

        $integral = $this->makeReader('ali@exemple.cm', '+237690000102');
        $this->paidSubscription($integral, 'integral');
        $this->loginReader($integral);
        self::assertStringContainsString('/edition-du-jour/2027-01-15.pdf', $this->body($this->get('/edition-du-jour')));
        $pdf = $this->get('/edition-du-jour/2027-01-15.pdf');
        self::assertSame(200, $pdf->getStatusCode());
        self::assertSame('application/pdf', $pdf->getHeaderLine('Content-Type'));
        self::assertStringContainsString('private', $pdf->getHeaderLine('Cache-Control'));
        self::assertSame(404, $this->get('/en/daily-edition/2027-01-15.pdf')->getStatusCode(), 'édition anglaise pas encore produite');
    }

    public function testProducedAtSixInEachLanguageByTheCron(): void
    {
        $tasks = (require \App\Kernel::ROOT . '/app/schedule.php')($this->app()->getContainer());
        $at = array_column($tasks, 'at', 'name');
        self::assertSame('06:00', $at['edition_du_jour_fr']);
        self::assertSame('06:05', $at['edition_du_jour_en']);

        $this->publishedAt($this->economie, 'Le coton relance Garoua', 'Cotton revives Garoua', '2027-01-14 07:00:00');
        $this->edition()->runToday('fr');
        $this->edition()->runToday('fr');
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM daily_editions WHERE day = '2027-01-15' AND lang = 'fr'")->fetchColumn(), 'une seule édition par jour et par langue');
    }

    private function publishedAt(int $section, string $fr, string $en, string $at): int
    {
        $id = $this->publishedIn($section, $fr, $en);
        $this->pdo->prepare('UPDATE articles SET first_published_at = ?, published_at = ? WHERE id = ?')->execute([$at, $at, $id]);

        return $id;
    }

    private function edition(): DailyEdition
    {
        return $this->service(DailyEdition::class);
    }
}
