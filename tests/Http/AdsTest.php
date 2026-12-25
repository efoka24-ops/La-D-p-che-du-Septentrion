<?php

declare(strict_types=1);

namespace Tests\Http;

use App\Ads\AdPolicy;
use App\Ads\AdRefused;
use App\Ads\AdStats;
use App\Ads\Campaigns;
use App\Common\Auth\Users;
use App\Public\Metrics\Beacon;
use Tests\Support\AppTestCase;
use Tests\Support\Publishes;

/** T063 (US13, FR-013) : campagnes programmées, chargées après le texte, statistiques par jour. */
final class AdsTest extends AppTestCase
{
    use Publishes;

    private string $dir;
    private int $commercial;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/dds-pub-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/pub', 0777, true);
        mkdir($this->dir . '/metrics', 0777, true);
        $this->configure(['ADS_DIR' => $this->dir . '/pub', 'METRICS_DIR' => $this->dir . '/metrics']);
        $this->commercial = $this->makeUser(['commercial'], 'commercial@exemple.test');
        $this->clock->freeze('2027-01-10 08:00:00');
    }

    protected function tearDown(): void
    {
        foreach (['pub', 'metrics'] as $sub) {
            array_map('unlink', glob("{$this->dir}/$sub/*") ?: []);
            @rmdir("{$this->dir}/$sub");
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function png(int $w, int $h, bool $noise = false): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefilledrectangle($im, 0, 0, $w, $h, imagecolorallocate($im, 200, 120, 40));
        if ($noise) {
            for ($i = 0; $i < $w * $h; $i += 1) {
                imagesetpixel($im, $i % $w, intdiv($i, $w), imagecolorallocate($im, random_int(0, 255), random_int(0, 255), random_int(0, 255)));
            }
        }
        $path = tempnam(sys_get_temp_dir(), 'pub');
        imagepng($im, $path, $noise ? 0 : 9);

        return $path;
    }

    /** @param array<string, string> $over */
    private function fields(array $over = []): array
    {
        return $over + [
            'slot' => 'pave', 'advertiser' => 'Brasseries du Nord', 'name' => 'Lancement', 'link_url' => 'https://annonceur.exemple.cm/offre',
            'alt_fr' => 'Offre de lancement', 'alt_en' => 'Launch offer', 'lang' => 'tous', 'starts_on' => '2027-01-12', 'ends_on' => '2027-01-20', 'weight' => '2',
        ];
    }

    private function section(): int
    {
        $rc = $this->user($this->makeUser(['redacteur_en_chef']));

        return $this->service(\App\Newsroom\Sections\Sections::class)->create($rc, ['name_fr' => 'Économie', 'name_en' => 'Economy']);
    }

    private function campaigns(): Campaigns
    {
        return $this->service(Campaigns::class);
    }

    private function user(int $id): \App\Common\Auth\CurrentUser
    {
        return $this->service(Users::class)->current($id);
    }

    /** @return list<array<string, mixed>> */
    private function actives(): array
    {
        return json_decode((string) file_get_contents($this->dir . '/pub/actives.json'), true)['campaigns'];
    }

    // Scénario 1 : campagne programmée, affichée aux dates prévues

    public function testScheduledCampaignFollowsItsDatesInTheActiveFile(): void
    {
        $id = $this->campaigns()->create($this->user($this->commercial), $this->fields(), $this->png(600, 500));
        $c = $this->campaigns()->find($id);
        self::assertSame('2027-01-11 23:00:00', $c['starts_at'], 'minuit au Cameroun, en UTC');
        self::assertSame('2027-01-20 22:59:59', $c['ends_at']);
        self::assertFileExists($this->dir . '/pub/' . $c['image_path']);
        self::assertSame([], $this->actives(), 'pas encore dans les 24 h');

        $this->clock->freeze('2027-01-11 12:00:00');
        $this->campaigns()->publishActive();
        $active = $this->actives();
        self::assertCount(1, $active);
        self::assertSame('pave', $active[0]['slot']);
        self::assertSame(strtotime('2027-01-11 23:00:00 UTC'), $active[0]['from'], 'le navigateur attend lui-même le début');
        self::assertSame(strtotime('2027-01-20 22:59:59 UTC'), $active[0]['until']);
        self::assertSame('/pub/' . $c['image_path'], $active[0]['img']);
        self::assertSame('https://annonceur.exemple.cm/offre', $active[0]['href']);
        self::assertSame(2, $active[0]['weight']);

        $this->campaigns()->setStatus($this->user($this->commercial), $id, 'suspendue');
        self::assertSame([], $this->actives(), 'suspendue : retirée aussitôt');
        $this->campaigns()->setStatus($this->user($this->commercial), $id, 'active');
        $this->clock->freeze('2027-01-21 08:00:00');
        $this->campaigns()->publishActive();
        self::assertSame([], $this->actives(), 'échue');

        self::assertNotEmpty($this->audit('publicite.creation'));
        self::assertNotEmpty($this->audit('publicite.statut'));
    }

    public function testCampaignIsRefusedWhenFormatLinkDatesOrRightsAreWrong(): void
    {
        $commercial = $this->user($this->commercial);
        $cases = [
            'proportions' => [$this->fields(), $this->png(600, 600)],
            'trop petite' => [$this->fields(), $this->png(150, 125)],
            'lien javascript' => [$this->fields(['link_url' => 'javascript:alert(1)']), $this->png(300, 250)],
            'fin avant début' => [$this->fields(['starts_on' => '2027-01-20', 'ends_on' => '2027-01-12']), $this->png(300, 250)],
            'emplacement inconnu' => [$this->fields(['slot' => 'interstitiel']), $this->png(300, 250)],
            'trop lourde' => [$this->fields(['slot' => 'colonne']), $this->png(600, 1200, true)],
        ];
        foreach ($cases as $label => [$fields, $file]) {
            try {
                $this->campaigns()->create($commercial, $fields, $file);
                self::fail("refus attendu : $label");
            } catch (AdRefused $e) {
                self::assertSame(422, $e->getCode(), $label);
            }
        }
        $notImage = tempnam(sys_get_temp_dir(), 'pub');
        file_put_contents($notImage, '<?php echo 1;');
        try {
            $this->campaigns()->create($commercial, $this->fields(), $notImage);
            self::fail('fichier non image accepté');
        } catch (AdRefused $e) {
            self::assertSame(422, $e->getCode());
        }

        foreach ([['journaliste'], ['administrateur'], ['directeur_publication']] as $roles) {
            try {
                $this->campaigns()->create($this->user($this->makeUser($roles)), $this->fields(), $this->png(300, 250));
                self::fail('refus attendu pour ' . $roles[0]);
            } catch (AdRefused $e) {
                self::assertSame(403, $e->getCode());
            }
        }
        self::assertSame([], $this->campaigns()->all());
    }

    // Chargement après le texte : le HTML ne contient que des emplacements vides

    public function testPublicPagesHoldOnlyEmptySlotsAndLoadAdsAfterTheText(): void
    {
        $section = $this->section();
        $id = $this->publishedIn($section, 'Le coton repart', 'Cotton is back');
        $this->campaigns()->create($this->user($this->commercial), $this->fields(['starts_on' => '2027-01-10']), $this->png(300, 250));

        $home = $this->body($this->get('/'));
        $article = $this->body($this->get('/economie/le-coton-repart'));
        $listing = $this->body($this->get('/economie'));
        foreach (['accueil' => [$home, ['haut', 'colonne', 'pied']], 'article' => [$article, ['haut', 'pave', 'pied']], 'rubrique' => [$listing, ['haut', 'liste', 'pied']]] as $page => [$html, $slots]) {
            foreach ($slots as $slot) {
                self::assertMatchesRegularExpression('#<div[^>]+data-pub="' . $slot . '"[^>]*hidden#', $html, "$page : $slot");
            }
            self::assertStringContainsString('<script src="/assets/js/site.js" defer></script>', $html, $page);
            self::assertStringNotContainsString('annonceur.exemple.cm', $html, "$page : aucune publicité dans le HTML servi");
            self::assertStringNotContainsString('/pub/', $html, $page);
        }
        self::assertStringNotContainsString('data-pub=', $this->body($this->get('/page-introuvable')), 'pas de publicité sur les pages d’erreur');
        self::assertGreaterThan(strpos($article, 'article__body'), strpos($article, 'data-pub="pave"'), 'le pavé vient après le texte');

        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/js/site.js');
        self::assertStringContainsString("addEventListener('load'", $js, 'chargée après la page');
        self::assertStringContainsString('/pub/actives.json', $js);
        self::assertStringContainsString('dds_sans_pub', $js, 'formules sans publicité (US12)');
        self::assertStringContainsString('sponsored noopener', $js);

        $rc = $this->makeUser(['redacteur_en_chef']);
        $this->loginAs($rc);
        $preview = $this->body($this->get("/redaction/articles/$id/apercu/fr"));
        self::assertStringNotContainsString('data-pub=', $preview, 'pas de publicité dans l’aperçu');
    }

    // Scénario 2 : sans publicité pour l'Intégral et l'Entreprise (dès US12)

    public function testAdFreePlans(): void
    {
        self::assertTrue(AdPolicy::showsAds(null), 'au MVP, tout le monde voit la publicité');
        self::assertTrue(AdPolicy::showsAds('essentiel'));
        self::assertFalse(AdPolicy::showsAds('integral'));
        self::assertFalse(AdPolicy::showsAds('entreprise'));
        self::assertSame('dds_sans_pub', AdPolicy::COOKIE);
    }

    // Scénario 3 : mention « sponsorisé »

    public function testSponsoredContentIsLabelledOnTheArticleAndOnCards(): void
    {
        $section = $this->section();
        $id = $this->publishedIn($section, 'Un partenaire investit', 'A partner invests');
        $this->pdo->exec("UPDATE articles SET sponsored = 1 WHERE id = $id");

        self::assertStringContainsString('Sponsorisé', $this->body($this->get('/economie/un-partenaire-investit')));
        self::assertStringContainsString('Sponsorisé', $this->body($this->get('/economie')));
        self::assertStringContainsString('Sponsored', $this->body($this->get('/en/economy')));
    }

    // Scénario 4 : affichages et clics par jour pour le commercial

    public function testDailyStatsAreImportedOnceAndShownToTheCommercial(): void
    {
        $id = $this->campaigns()->create($this->user($this->commercial), $this->fields(['starts_on' => '2027-01-09']), $this->png(300, 250));
        $beacon = new Beacon($this->dir . '/metrics');
        $day1 = strtotime('2027-01-09 12:00:00 UTC');
        $day2 = strtotime('2027-01-09 23:30:00 UTC'); // 00:30 le 10 au Cameroun
        foreach (range(1, 4) as $n) {
            $beacon->handle(['p' => (string) $id, 'e' => 'i'], 'Mozilla', $day1);
        }
        $beacon->handle(['p' => (string) $id, 'e' => 'k'], 'Mozilla', $day1);
        $beacon->handle(['p' => (string) $id, 'e' => 'i'], 'Mozilla', $day2);
        $beacon->handle(['p' => (string) $id, 'e' => 'i'], 'Googlebot/2.1', $day2);
        $headers = $beacon->handle(['p' => 'x', 'e' => 'i'], 'Mozilla', $day2);
        self::assertArrayNotHasKey('Set-Cookie', $headers);
        self::assertFileExists($this->dir . '/metrics/pub-2027010912.log');

        $stats = $this->service(AdStats::class);
        self::assertSame(6, $stats->import());
        self::assertSame(0, $stats->import(), 'pas de double compte');
        $beacon->handle(['p' => (string) $id, 'e' => 'k'], 'Mozilla', $day2);
        self::assertSame(1, $stats->import(), 'lecture incrémentale');

        self::assertSame([
            ['day' => '2027-01-10', 'impressions' => 1, 'clicks' => 1],
            ['day' => '2027-01-09', 'impressions' => 4, 'clicks' => 1],
        ], $stats->daily($id));
        self::assertSame(0, (new \App\Public\Metrics\Audience($this->pdo, $this->clock, $this->service(\App\Public\Listings::class), $this->dir . '/metrics'))->import(), 'l’audience ignore les fichiers pub-');

        $this->loginAs($this->commercial);
        $list = $this->body($this->get('/redaction/publicite'));
        self::assertStringContainsString('Lancement', $list);
        $detail = $this->body($this->get("/redaction/publicite/$id"));
        self::assertStringContainsString('10/01/2027', $detail);
        self::assertStringContainsString('25,0 %', $detail, 'taux de clic du 9 : 1 sur 4');

        $this->clock->freeze('2027-01-12 09:00:00');
        $stats->import();
        self::assertFileDoesNotExist($this->dir . '/metrics/pub-2027010912.log', 'fichier lu et âgé de plus de 48 h supprimé');
    }

    public function testBackOfficeRightsAndForm(): void
    {
        $this->loginAs($this->commercial);
        self::assertSame(200, $this->get('/redaction/publicite/nouvelle')->getStatusCode());
        self::assertStringContainsString('/redaction/publicite', $this->body($this->get('/redaction/monetisation')));

        $id = $this->campaigns()->create($this->user($this->commercial), $this->fields(), $this->png(300, 250));
        $response = $this->submit("/redaction/publicite/$id/statut", ['status' => 'suspendue']);
        self::assertRedirect("/redaction/publicite/$id", $response);
        self::assertSame('suspendue', $this->campaigns()->find($id)['status']);
        $response = $this->submit("/redaction/publicite/$id", $this->fields(['name' => 'Lancement prolongé', 'ends_on' => '2027-01-31']));
        self::assertRedirect("/redaction/publicite/$id", $response);
        self::assertSame('Lancement prolongé', $this->campaigns()->find($id)['name']);

        $dp = $this->makeUser(['directeur_publication']);
        $this->loginAs($dp);
        self::assertSame(200, $this->get('/redaction/publicite')->getStatusCode(), 'le DP consulte');
        self::assertStringNotContainsString('name="advertiser"', $this->body($this->get("/redaction/publicite/$id")), 'sans formulaire');
        self::assertSame(403, $this->get('/redaction/publicite/nouvelle')->getStatusCode());

        foreach ([['journaliste'], ['administrateur']] as $roles) {
            $this->loginAs($this->makeUser($roles));
            self::assertSame(403, $this->get('/redaction/publicite')->getStatusCode(), $roles[0]);
            self::assertSame(403, $this->get("/redaction/publicite/$id")->getStatusCode(), $roles[0]);
        }
    }
}
