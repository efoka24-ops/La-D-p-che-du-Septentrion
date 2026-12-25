<?php

declare(strict_types=1);

namespace Tests\Http;

use App\Common\Auth\Users;
use App\Common\Clock;
use App\Newsroom\Sections\Sections;
use App\Public\Metrics\AudienceReport;
use App\Public\Metrics\ConversionSource;
use Tests\Support\AppTestCase;
use Tests\Support\Publishes;

/**
 * T101 (US15, FR-015) : statistiques d'audience de la rédaction, à partir des agrégats de T054
 * (page_views_daily pour les jours agrégés, page_views_hourly pour les heures récentes), sans donnée personnelle.
 */
final class AudienceDashboardTest extends AppTestCase
{
    use Publishes;

    private int $economie;
    private int $sport;
    private int $a;
    private int $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configure(['FEATURES_V2' => '1', 'FEATURES_V3' => '1']);
        $rc = $this->service(Users::class)->current($this->makeUser(['redacteur_en_chef']));
        $sections = $this->service(Sections::class);
        $this->economie = $sections->create($rc, ['name_fr' => 'Économie', 'name_en' => 'Economy']);
        $this->sport = $sections->create($rc, ['name_fr' => 'Sport', 'name_en' => 'Sport']);
        $this->service(Clock::class)->freeze('2027-01-10 08:00:00');
        $this->a = $this->publishedIn($this->economie, 'Le coton repart', 'Cotton rebounds');
        $this->b = $this->publishedIn($this->sport, 'Coton Sport gagne', 'Coton Sport wins');

        // Jours déjà agrégés (8 et 9 janvier), puis heures récentes du 10, pas encore agrégées
        $this->daily($this->a, '2027-01-08', 'search', 0, 10, 4);
        $this->daily($this->a, '2027-01-08', 'social', 1, 20, 6);
        $this->daily($this->a, '2027-01-09', 'direct', 1, 30, 10);
        $this->daily($this->b, '2027-01-09', 'newsletter', 0, 5, 5);
        // Heures du 9 encore présentes mais déjà comptées dans page_views_daily : ne pas compter deux fois
        $this->hourly($this->a, '2027-01-09 12:00:00', 'direct', 1, 30, 10);
        $this->hourly($this->a, '2027-01-10 06:00:00', 'social', 1, 7, 2);
        $this->hourly($this->b, '2027-01-10 07:00:00', 'other', 0, 3, 0);
        // Hors période de 7 jours
        $this->daily($this->a, '2026-12-20', 'direct', 0, 999, 1);
    }

    private function daily(int $article, string $day, string $source, int $mobile, int $views, int $completes): void
    {
        $this->pdo->prepare('INSERT INTO page_views_daily (article_id, day, source, mobile, views, completes) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$article, $day, $source, $mobile, $views, $completes]);
    }

    private function hourly(int $article, string $hour, string $source, int $mobile, int $views, int $completes): void
    {
        $this->pdo->prepare('INSERT INTO page_views_hourly (article_id, hour, source, mobile, views, completes) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$article, $hour, $source, $mobile, $views, $completes]);
    }

    public function testTotalsCombineDailyAndRecentHoursWithoutDoubleCount(): void
    {
        $report = $this->service(AudienceReport::class)->build(7);

        self::assertSame('2027-01-04', $report['from']);
        self::assertSame('2027-01-10', $report['to']);
        self::assertSame(75, $report['totals']['views'], '10 + 20 + 30 + 5 + 7 + 3, sans les heures du 9 déjà agrégées ni le 20 décembre');
        self::assertSame(27, $report['totals']['completes']);
        self::assertSame(36, $report['totals']['completion_rate'], '27 / 75');
        self::assertSame(76, $report['totals']['mobile_share'], '(20 + 30 + 7) / 75');

        $days = array_column($report['days'], 'views', 'day');
        self::assertCount(7, $report['days'], 'un point par jour, même vide');
        self::assertSame(0, $days['2027-01-07']);
        self::assertSame(30, $days['2027-01-08']);
        self::assertSame(35, $days['2027-01-09']);
        self::assertSame(10, $days['2027-01-10']);

        self::assertSame(['direct' => 30, 'search' => 10, 'social' => 27, 'newsletter' => 5, 'other' => 3], array_column($report['sources'], 'views', 'source'));
    }

    public function testThirtyDaysIncludesOlderAggregates(): void
    {
        $report = $this->service(AudienceReport::class)->build(30);

        self::assertCount(30, $report['days']);
        self::assertSame(75 + 999, $report['totals']['views']);
    }

    public function testTopArticlesAndSectionsListOnlyPublishedArticles(): void
    {
        $this->pdo->exec("UPDATE articles SET status = 'depublie' WHERE id = {$this->b}");
        $report = $this->service(AudienceReport::class)->build(7);

        self::assertSame([$this->a], array_column($report['articles'], 'id'), 'un article retiré ne figure plus dans le classement');
        self::assertSame('Le coton repart', $report['articles'][0]['title']);
        self::assertSame(67, $report['articles'][0]['views']);
        self::assertSame(['Économie' => 67], array_column($report['sections'], 'views', 'name'));
    }

    public function testFilterBySectionAndArticle(): void
    {
        $report = $this->service(AudienceReport::class);

        self::assertSame(67, $report->build(7, section: $this->economie)['totals']['views']);
        self::assertSame(8, $report->build(7, article: $this->b)['totals']['views']);
    }

    public function testPaywallConversionIsAnExtensionPointEmptyUntilSubscriptions(): void
    {
        $report = $this->service(AudienceReport::class)->build(7);
        self::assertNull($report['conversion'], 'rien avant l\'abonnement (US12)');

        $source = new class implements ConversionSource {
            public function conversions(string $from, string $to, ?int $section = null, ?int $article = null): array
            {
                return ['paywall_views' => 40, 'subscriptions' => 2];
            }
        };
        $withSource = new AudienceReport($this->pdo, $this->service(Clock::class), $source);
        self::assertSame(['paywall_views' => 40, 'subscriptions' => 2, 'rate' => 5.0], $withSource->build(7)['conversion']);
    }

    public function testNewsroomSeesTheScreenWithChartAndNoPersonalData(): void
    {
        $this->loginAs($this->makeUser(['secretaire_redaction']));
        $response = $this->get('/redaction/audience?periode=7');
        $html = $this->body($response);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Lectures', $html);
        self::assertStringContainsString('Lectures complètes', $html);
        self::assertStringContainsString('Part mobile', $html);
        self::assertStringContainsString('<svg', $html, 'graphique dessiné côté serveur, sans bibliothèque JavaScript');
        self::assertStringContainsString('Le coton repart', $html);
        self::assertStringContainsString('Conversion', $html);
        self::assertStringNotContainsString('<script', $html);
        self::assertStringContainsString('no-store', $response->getHeaderLine('Cache-Control'));
    }

    public function testCsvExport(): void
    {
        $this->loginAs($this->makeUser(['redacteur_en_chef']));
        $response = $this->get('/redaction/audience/export.csv?periode=7');

        self::assertSame(200, $response->getStatusCode());
        self::assertStringStartsWith('text/csv', $response->getHeaderLine('Content-Type'));
        self::assertStringContainsString('attachment', $response->getHeaderLine('Content-Disposition'));
        $lines = array_values(array_filter(explode("\n", $this->body($response))));
        self::assertSame('jour;article;titre;rubrique;lectures;lectures_completes;lectures_mobiles', trim($lines[0], "\u{FEFF}\r"));
        self::assertContains("2027-01-08;{$this->a};\"Le coton repart\";Économie;30;10;20", array_map('trim', $lines));
    }

    public function testCommercialAndAdministratorHaveNoAccess(): void
    {
        foreach (['commercial', 'administrateur', 'contributeur'] as $role) {
            $this->loginAs($this->makeUser([$role]));
            self::assertSame(403, $this->get('/redaction/audience')->getStatusCode(), $role);
        }
    }

    public function testHiddenBeforeV3(): void
    {
        $this->configure(['FEATURES_V2' => '1', 'FEATURES_V3' => '0']);
        $this->loginAs($this->makeUser(['redacteur_en_chef']));

        self::assertSame(404, $this->get('/redaction/audience')->getStatusCode());
        self::assertStringNotContainsString('/redaction/audience', $this->body($this->get('/redaction/tableau-de-bord')));
    }
}
