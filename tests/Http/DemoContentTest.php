<?php

declare(strict_types=1);

namespace Tests\Http;

use App\Common\Demo\DemoContent;
use Tests\Support\AppTestCase;

final class DemoContentTest extends AppTestCase
{
    public function testDemoStepsNeedTheDeployToken(): void
    {
        self::assertSame(404, $this->request('POST', '/_deploy/demo', ['step' => 'base'])->getStatusCode());
        $this->configure(['DEPLOY_TOKEN' => 'jeton-de-deploiement']);
        self::assertSame(403, $this->request('POST', '/_deploy/demo', ['step' => 'base'], ['X-Deploy-Token' => 'mauvais'])->getStatusCode());
        self::assertSame(400, $this->request('POST', '/_deploy/demo', ['step' => 'rien'], ['X-Deploy-Token' => 'jeton-de-deploiement'])->getStatusCode());
    }

    public function testFillsEverySectionThenPurges(): void
    {
        $this->configure(['DEPLOY_TOKEN' => 'jeton-de-deploiement']);
        foreach (DemoContent::steps() as $step) {
            $r = $this->request('POST', '/_deploy/demo', ['step' => $step], ['X-Deploy-Token' => 'jeton-de-deploiement']);
            self::assertSame(200, $r->getStatusCode(), $step . ' : ' . $this->body($r));
        }

        self::assertSame(90, (int) $this->pdo->query("SELECT COUNT(*) FROM articles WHERE status = 'publie'")->fetchColumn());
        self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM users WHERE status = 'active'")->fetchColumn(), 'comptes de démonstration suspendus : l’installation invitera le vrai RC');
        $home = $this->body($this->request('GET', '/'));
        self::assertStringContainsString('[Démo]', $home);
        self::assertStringContainsString('/media/', $home, 'illustrations à la une');
        $economie = $this->body($this->request('GET', '/economie'));
        self::assertGreaterThanOrEqual(10, substr_count($economie, 'card-article__title'));

        $purge = $this->request('POST', '/_deploy/demo', ['step' => 'purge'], ['X-Deploy-Token' => 'jeton-de-deploiement']);
        self::assertSame(200, $purge->getStatusCode(), $this->body($purge));
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM articles')->fetchColumn());
        self::assertStringNotContainsString('[Démo]', $this->body($this->request('GET', '/')));
    }
}
