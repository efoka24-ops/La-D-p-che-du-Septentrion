<?php

declare(strict_types=1);

namespace Tests\Http;

use App\Common\Features;
use App\Common\Http\FeatureGate;
use Tests\Support\AppTestCase;

final class SocleTest extends AppTestCase
{
    public function testFrenchAndEnglishHomePages(): void
    {
        $this->pdo->exec("INSERT INTO sections (name_fr, name_en, slug_fr, slug_en, menu_order, created_at)
                          VALUES ('Politique', 'Politics', 'politique', 'politics', 1, '2027-01-01 00:00:00')");

        $fr = $this->request('GET', '/');
        self::assertSame(200, $fr->getStatusCode());
        self::assertStringContainsString('<html lang="fr">', $this->body($fr));
        self::assertStringContainsString('href="/politique"', $this->body($fr));

        $en = $this->request('GET', '/en/');
        self::assertSame(200, $en->getStatusCode());
        self::assertStringContainsString('<html lang="en">', $this->body($en));
        self::assertStringContainsString('href="/en/politics"', $this->body($en));
    }

    public function testUnknownPageIsA404InTheVisitorLanguage(): void
    {
        $fr = $this->request('GET', '/nulle-part');
        self::assertSame(404, $fr->getStatusCode());
        self::assertStringContainsString('Page introuvable', $this->body($fr));

        $en = $this->request('GET', '/en/nowhere');
        self::assertSame(404, $en->getStatusCode());
        self::assertStringContainsString('Page not found', $this->body($en));
    }

    public function testFormWithoutCsrfTokenIsRefused(): void
    {
        $this->app()->post('/essai', function ($rq, $rs) {
            $rs->getBody()->write('reçu');

            return $rs;
        });

        self::assertSame(403, $this->request('POST', '/essai', ['x' => '1'])->getStatusCode());
        self::assertSame(403, $this->request('POST', '/essai', ['_csrf' => str_repeat('0', 64)])->getStatusCode());
        self::assertSame('reçu', $this->body($this->submit('/essai')));
    }

    public function testMilestoneGateHidesRoutes(): void
    {
        $this->app()->get('/_abonnement', fn ($rq, $rs) => $rs)->add(new FeatureGate(new Features(), Features::V2));

        self::assertSame(404, $this->request('GET', '/_abonnement')->getStatusCode());
    }

    public function testDeployEndpointIsAbsentWithoutToken(): void
    {
        self::assertSame(404, $this->request('POST', '/_deploy/migrate')->getStatusCode());
    }

    public function testDeployEndpointChecksTokenAndMigrates(): void
    {
        $this->configure(['DEPLOY_TOKEN' => 'jeton-de-deploiement']);

        $refused = $this->request('POST', '/_deploy/migrate', [], ['X-Deploy-Token' => 'mauvais']);
        self::assertSame(403, $refused->getStatusCode());

        $ok = $this->request('POST', '/_deploy/migrate', [], ['X-Deploy-Token' => 'jeton-de-deploiement']);
        self::assertSame(200, $ok->getStatusCode());
        self::assertSame(['applied' => []], json_decode($this->body($ok), true), 'déjà à jour');
    }

    public function testDeployEmptiesPageCacheSoNewTemplatesShow(): void
    {
        $dir = sys_get_temp_dir() . '/dds-cache-' . bin2hex(random_bytes(4));
        mkdir($dir . '/economie/article', 0777, true);
        file_put_contents($dir . '/index.html', 'ancienne page');
        file_put_contents($dir . '/economie/article/index.html', 'ancienne page');
        file_put_contents($dir . '/.gitkeep', '');
        $this->configure(['DEPLOY_TOKEN' => 'jeton-de-deploiement', 'PAGE_CACHE_DIR' => $dir]);

        $this->request('POST', '/_deploy/migrate', [], ['X-Deploy-Token' => 'jeton-de-deploiement']);

        self::assertSame(['.gitkeep'], array_values(array_diff(scandir($dir), ['.', '..'])), 'pages en cache effacées après un déploiement');
        unlink($dir . '/.gitkeep');
        rmdir($dir);
    }

    public function testDeployWritesTheActiveAdsFileSoPagesNeverGetA404(): void
    {
        // Sans cron, /pub/actives.json n'existait pas : chaque page recevait une 404 (audit Lighthouse du 2026-12-27)
        $dir = sys_get_temp_dir() . '/dds-pub-' . bin2hex(random_bytes(4));
        $this->configure(['DEPLOY_TOKEN' => 'jeton-de-deploiement', 'ADS_DIR' => $dir]);

        $ok = $this->request('POST', '/_deploy/migrate', [], ['X-Deploy-Token' => 'jeton-de-deploiement']);

        self::assertSame(200, $ok->getStatusCode(), $this->body($ok));
        self::assertFileExists($dir . '/actives.json');
        self::assertSame([], json_decode((string) file_get_contents($dir . '/actives.json'), true)['campaigns']);
        unlink($dir . '/actives.json');
        rmdir($dir);
    }

    public function testBackupOnDemandNeedsTheDeployToken(): void
    {
        $dir = sys_get_temp_dir() . '/dds-sauvegardes-' . bin2hex(random_bytes(4));
        $this->configure(['DEPLOY_TOKEN' => 'jeton-de-deploiement', 'BACKUP_DIR' => $dir]);

        self::assertSame(403, $this->request('POST', '/_deploy/backup', [], ['X-Deploy-Token' => 'mauvais'])->getStatusCode());
        $ok = $this->request('POST', '/_deploy/backup', [], ['X-Deploy-Token' => 'jeton-de-deploiement']);
        self::assertSame(200, $ok->getStatusCode(), $this->body($ok));
        $data = json_decode($this->body($ok), true);
        self::assertFileExists($dir . '/' . $data['backup']);

        foreach (glob($dir . '/*') ?: [] as $f) {
            unlink($f);
        }
        rmdir($dir);
    }

    public function testHealthCheck(): void
    {
        self::assertSame('ok', $this->body($this->request('GET', '/sante')));
    }
}
