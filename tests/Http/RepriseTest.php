<?php

declare(strict_types=1);

namespace Tests\Http;

use App\Common\Auth\Users;
use App\Common\Jobs\Queue;
use App\Common\Jobs\Worker;
use App\Import\ImageFetcher;
use App\Kernel;
use App\Newsroom\Sections\Sections;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;
use Tests\Support\AppTestCase;

/** T069 (US18, scénarios 4 et 10) : écran Reprise, droits par rôle, import lancé sans ligne de commande. */
final class RepriseTest extends AppTestCase
{
    private string $dir;
    private int $section;
    private int $rc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/dds-reprise-' . bin2hex(random_bytes(4));
        mkdir("$this->dir/imports", 0777, true);
        $this->configure(['IMPORT_DIR' => "$this->dir/imports", 'MEDIA_STORAGE_DIR' => "$this->dir/m", 'MEDIA_PUBLIC_DIR' => "$this->dir/p"]);
        $this->overrides[ImageFetcher::class] = new class implements ImageFetcher {
            public function fetch(string $url): ?string
            {
                return null;
            }
        };
        $this->rc = $this->makeUser(['redacteur_en_chef']);
        $this->section = $this->service(Sections::class)->create($this->service(Users::class)->current($this->rc), ['name_fr' => 'Société', 'name_en' => 'Society']);
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->dir);
        parent::tearDown();
    }

    public function testScreenAccessFollowsRoles(): void
    {
        $this->loginAs($this->rc);
        $page = $this->body($this->get('/redaction/reprise'));
        self::assertStringContainsString('Lancer l’import d’un lot', $page);
        self::assertStringContainsString('href="/redaction/reprise"', $page, 'entrée de menu');

        foreach (['directeur_publication', 'secretaire_redaction'] as $role) {
            $this->loginAs($this->makeUser([$role]));
            $response = $this->get('/redaction/reprise');
            self::assertSame(200, $response->getStatusCode(), $role);
            self::assertStringNotContainsString('Lancer l’import', $this->body($response), "$role ne lance pas d’import");
        }
        foreach (['journaliste', 'administrateur', 'commercial'] as $role) {
            $this->loginAs($this->makeUser([$role], sections: $role === 'journaliste' ? [$this->section] : []));
            self::assertSame(403, $this->get('/redaction/reprise')->getStatusCode(), $role);
            self::assertSame(403, $this->get('/redaction/reprise/lots/1')->getStatusCode(), $role);
        }
        $this->loginAs($this->makeUser(['secretaire_redaction']));
        self::assertSame(403, $this->upload('lot.jsonl', "{}\n")->getStatusCode(), 'lancement réservé au rédacteur en chef');
    }

    public function testEditorInChiefLaunchesTheImportFromTheScreenThenVerifiesAndPublishes(): void
    {
        $this->loginAs($this->rc);
        $lines = json_encode(['id' => 'a-1', 'title' => 'Les inondations de 2012 à Kousseri', 'html' => '<p>Le Logone est sorti de son lit.</p>', 'date' => '2012-09-14', 'section' => 'Société', 'url' => 'http://ancien.example.cm/?p=1'], JSON_UNESCAPED_UNICODE)
            . "\n" . json_encode(['id' => 'a-2', 'title' => ''], JSON_UNESCAPED_UNICODE) . "\n";
        $response = $this->upload('archives-2012.jsonl', $lines, ['source' => 'Ancien site', 'section_id' => (string) $this->section, 'default_credit' => 'Archives']);
        self::assertSame(303, $response->getStatusCode());
        $batch = (int) $this->pdo->query('SELECT id FROM import_batches')->fetchColumn();
        self::assertSame("/redaction/reprise/lots/$batch", $response->getHeaderLine('Location'));
        self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM articles WHERE origin = 'repris'")->fetchColumn(), 'l’import attend le cron');
        self::assertStringContainsString('En attente du cron', $this->body($this->get('/redaction/reprise')));

        (new Worker($this->service(Queue::class), (require Kernel::ROOT . '/app/jobs.php')($this->app()->getContainer())))->run();

        $page = $this->body($this->get("/redaction/reprise/lots/$batch"));
        self::assertStringContainsString('Les inondations de 2012 à Kousseri', $page);
        self::assertStringContainsString('Titre manquant', $page, 'erreurs d’import listées');
        self::assertMatchesRegularExpression('#<li><strong>1</strong> Importés</li>.*<li><strong>1</strong> À vérifier</li>.*<li><strong>1</strong> Erreurs d’import</li>#s', $page);
        $id = (int) $this->pdo->query("SELECT id FROM articles WHERE origin = 'repris'")->fetchColumn();

        // Le directeur de la publication suit l'avancement depuis son tableau de bord
        $this->loginAs($this->makeUser(['directeur_publication']));
        self::assertMatchesRegularExpression('#<li><strong>1</strong> À vérifier</li>#', $this->body($this->get('/redaction/tableau-de-bord')));
        self::assertSame(403, $this->submit("/redaction/reprise/articles/$id/verifier")->getStatusCode());

        $sr = $this->makeUser(['secretaire_redaction']);
        $this->loginAs($sr);
        self::assertSame(303, $this->submit("/redaction/reprise/articles/$id/verifier")->getStatusCode());
        self::assertSame('verifie', $this->pdo->query("SELECT status FROM articles WHERE id = $id")->fetchColumn());
        self::assertSame(403, $this->submit("/redaction/reprise/lots/$batch/mettre-en-ligne")->getStatusCode());

        $this->loginAs($this->rc);
        self::assertRedirect("/redaction/reprise/lots/$batch", $this->submit("/redaction/reprise/lots/$batch/mettre-en-ligne"));
        self::assertSame('publie', $this->pdo->query("SELECT status FROM articles WHERE id = $id")->fetchColumn());
        self::assertSame('2012-09-13 23:00:00', $this->pdo->query("SELECT first_published_at FROM articles WHERE id = $id")->fetchColumn(), 'minuit au Cameroun');
        $this->session->set('user_id', null);
        self::assertSame(200, $this->get('/societe/les-inondations-de-2012-a-kousseri')->getStatusCode());
    }

    public function testBlockingProblemGreysOutTheVerifyButton(): void
    {
        $this->loginAs($this->rc);
        $this->upload('lot.jsonl', json_encode(['id' => 'b-1', 'title' => 'Sans texte', 'html' => '']) . "\n", ['section_id' => (string) $this->section]);
        (new Worker($this->service(Queue::class), (require Kernel::ROOT . '/app/jobs.php')($this->app()->getContainer())))->run();
        $batch = (int) $this->pdo->query('SELECT id FROM import_batches')->fetchColumn();
        $page = $this->body($this->get("/redaction/reprise/lots/$batch"));
        self::assertStringContainsString('Points bloquants', $page);
        self::assertStringContainsString('incomplète', $page);
        self::assertMatchesRegularExpression('#<button class="btn btn--small" type="submit" disabled[^>]*>Marquer vérifié</button>#', $page);
    }

    /** @param array<string, string> $form */
    private function upload(string $name, string $content, array $form = []): ResponseInterface
    {
        $path = tempnam($this->dir, 'up');
        file_put_contents($path, $content);
        $file = new UploadedFile((new StreamFactory())->createStreamFromFile($path), $name, 'application/octet-stream', strlen($content), UPLOAD_ERR_OK);
        $request = (new ServerRequestFactory())->createServerRequest('POST', 'https://www.exemple.test/redaction/reprise/lots', ['REMOTE_ADDR' => '197.159.0.10'])
            ->withParsedBody($form + ['_csrf' => $this->session->csrfToken(), 'source' => 'ancien-site', 'section_id' => (string) $this->section])
            ->withUploadedFiles(['fichier' => $file]);

        return $this->app()->handle($request);
    }
}
