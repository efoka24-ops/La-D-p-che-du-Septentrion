<?php

declare(strict_types=1);

namespace Tests\Http;

use App\Common\Auth\Users;
use App\Common\Clock;
use App\Newsroom\Sections\Sections;
use App\Public\Metrics\Audience;
use App\Public\Metrics\Beacon;
use Tests\Support\AppTestCase;
use Tests\Support\Publishes;

/** T054 (US1, FR-015) : mesure sans cookie, import horaire, plus lus sur 24 h, agrégat de nuit. */
final class AudienceTest extends AppTestCase
{
    use Publishes;

    private string $dir;
    private int $section;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/dds-metrics-' . bin2hex(random_bytes(4));
        $this->configure(['METRICS_DIR' => $this->dir]);
        $rc = $this->service(Users::class)->current($this->makeUser(['redacteur_en_chef']));
        $this->section = $this->service(Sections::class)->create($rc, ['name_fr' => 'Économie', 'name_en' => 'Economy']);
        $this->service(Clock::class)->freeze('2027-01-10 08:00:00');
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        @rmdir($this->dir);
        parent::tearDown();
    }

    public function testBeaconWritesAnonymousLineWithoutCookieOrDatabase(): void
    {
        $beacon = new Beacon($this->dir);
        $headers = $beacon->handle(['a' => '42', 'e' => 'v', 's' => 'search'], 'Mozilla/5.0 (Linux; Android 14) Mobile Safari', 1768032000);

        self::assertArrayNotHasKey('Set-Cookie', $headers);
        self::assertSame('no-store', $headers['Cache-Control']);
        $files = glob($this->dir . '/*.log');
        self::assertCount(1, $files);
        self::assertSame('2026011008.log', basename($files[0]));
        self::assertSame("1768032000\t42\tv\tsearch\t1\n", file_get_contents($files[0]), 'ni adresse IP, ni navigateur, ni identifiant');

        $beacon->handle(['a' => 'x', 'e' => 'v'], 'Mozilla', 1768032000);
        $beacon->handle(['a' => '42', 'e' => 'z'], 'Mozilla', 1768032000);
        $beacon->handle(['a' => '42', 'e' => 'v'], 'Googlebot/2.1 (+http://www.google.com/bot.html)', 1768032000);
        $beacon->handle(['a' => '42', 'e' => 'c', 's' => '<script>'], 'Mozilla', 1768032000);
        self::assertSame("1768032000\t42\tv\tsearch\t1\n1768032000\t42\tc\tother\t0\n", file_get_contents($files[0]), 'entrées invalides et robots ignorés');
    }

    public function testImportIsIncrementalAndMostReadCoversTwentyFourHours(): void
    {
        $ids = [];
        foreach (['Un', 'Deux', 'Trois', 'Quatre', 'Cinq', 'Six'] as $i => $title) {
            $ids[$i] = $this->publishedIn($this->section, "Article $title", "Story $title");
        }
        $beacon = new Beacon($this->dir);
        $now = strtotime('2027-01-10 08:00:00 UTC');
        // Article Six lu il y a 30 h : hors des 24 h
        foreach (range(1, 9) as $n) {
            $beacon->handle(['a' => (string) $ids[5], 'e' => 'v'], 'Mozilla', $now - 30 * 3600);
        }
        foreach ([0 => 5, 1 => 4, 2 => 3, 3 => 2, 4 => 1] as $i => $views) {
            foreach (range(1, $views) as $n) {
                $beacon->handle(['a' => (string) $ids[$i], 'e' => 'v', 's' => 'social'], 'Mozilla', $now - 600);
            }
        }
        $beacon->handle(['a' => (string) $ids[0], 'e' => 'c'], 'Mozilla', $now - 600);

        $audience = $this->service(Audience::class);
        self::assertSame(25, $audience->import());
        self::assertSame(0, $audience->import(), 'rien de nouveau : pas de double compte');
        $beacon->handle(['a' => (string) $ids[4], 'e' => 'v'], 'Mozilla', $now - 60);
        self::assertSame(1, $audience->import(), 'reprise après la dernière ligne lue');

        $audience->refreshMostRead();
        self::assertSame([$ids[0], $ids[1], $ids[2], $ids[3], $ids[4]], array_column($audience->mostRead('fr'), 'id'));
        self::assertSame(1, (int) $this->pdo->query("SELECT completes FROM page_views_hourly WHERE article_id = {$ids[0]} AND completes > 0")->fetchColumn());

        $home = $this->body($this->get('/'));
        self::assertStringContainsString('Les plus lus', $home);
        self::assertLessThan(strpos($home, 'Article Deux'), strpos($home, 'Article Un'));
        self::assertStringContainsString('Most read', $this->body($this->get('/en/')));
        self::assertSame('', $this->get('/')->getHeaderLine('Set-Cookie'));
    }

    public function testNightlyAggregationKeepsTwoDaysOfHours(): void
    {
        $id = $this->publishedIn($this->section, 'Article Un', 'Story One');
        $beacon = new Beacon($this->dir);
        $now = strtotime('2027-01-10 08:00:00 UTC');
        $beacon->handle(['a' => (string) $id, 'e' => 'v', 's' => 'search'], 'Mobile', $now - 72 * 3600);
        $beacon->handle(['a' => (string) $id, 'e' => 'v', 's' => 'search'], 'Mobile', $now - 72 * 3600 + 60);
        $beacon->handle(['a' => (string) $id, 'e' => 'c', 's' => 'search'], 'Mobile', $now - 72 * 3600 + 120);
        $beacon->handle(['a' => (string) $id, 'e' => 'v'], 'Mozilla', $now - 3600);

        $audience = $this->service(Audience::class);
        $audience->import();
        $audience->nightly();

        $daily = $this->pdo->query('SELECT day, source, mobile, views, completes FROM page_views_daily ORDER BY day')->fetchAll();
        self::assertSame([['day' => '2027-01-07', 'source' => 'search', 'mobile' => 1, 'views' => 2, 'completes' => 1]], array_map(fn ($r) => array_map(fn ($v) => is_numeric($v) && !str_contains((string) $v, '-') ? (int) $v : $v, $r), $daily), 'jours complets seulement');
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM page_views_hourly')->fetchColumn(), 'heures de plus de 48 h retirées');
        self::assertCount(1, glob($this->dir . '/*.log'), 'fichiers lus et anciens supprimés');
    }
}
