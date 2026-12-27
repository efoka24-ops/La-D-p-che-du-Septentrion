<?php

declare(strict_types=1);

namespace App\Common\Http;

use App\Common\Config;
use App\Common\Database\Migrator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpNotFoundException;

/**
 * Déploiement sans SSH (plan, point 20) : infra/deploy.ps1 appelle POST /_deploy/migrate
 * avec l'en-tête X-Deploy-Token. Sans DEPLOY_TOKEN configuré, la route n'existe pas (404).
 */
final class DeployController
{
    /**
     * @param list<string> $cacheDirs dossiers vidés après les migrations (gabarits compilés, pages en cache)
     * @param (\Closure(): \App\Common\Backup\Backup)|null $backup sauvegarde de la base avant toute migration (T102)
     */
    public function __construct(private Config $config, private Migrator $migrator, private array $cacheDirs = [], private ?\Closure $backup = null, private ?\Closure $afterMigrate = null)
    {
    }

    public function migrate(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $expected = $this->config->get('DEPLOY_TOKEN');
        if ($expected === '') {
            throw new HttpNotFoundException($request);
        }
        if (!hash_equals($expected, $request->getHeaderLine('X-Deploy-Token'))) {
            return $this->json($response->withStatus(403), ['error' => 'jeton refusé']);
        }

        try {
            $saved = null;
            if ($this->backup !== null && $this->migrator->pending() !== []) {
                $saved = basename(($this->backup)()->dump());
            }
            $applied = $this->migrator->migrate();
        } catch (\RuntimeException $e) {
            return $this->json($response->withStatus(500), ['error' => $e->getMessage()]);
        }

        foreach ($this->cacheDirs as $dir) {
            self::clear($dir);
        }
        // Fichiers statiques que les pages lisent (ex. /pub/actives.json) : présents même avant le premier cron
        if ($this->afterMigrate !== null) {
            try {
                ($this->afterMigrate)();
            } catch (\Throwable) {
                // Le cron (toutes les 5 min) réécrira le fichier ; un échec ici ne doit pas faire échouer le déploiement
            }
        }

        return $this->json($response, ['applied' => $applied] + ($saved ? ['backup' => $saved] : []));
    }

    /**
     * Contenu de démonstration avant le lancement (POST /_deploy/demo, champ « step ») : voir
     * App\Common\Demo\DemoContent. Même jeton que les migrations.
     *
     * @param \Closure(): \App\Common\Demo\DemoContent $demo
     */
    public function demo(ServerRequestInterface $request, ResponseInterface $response, \Closure $demo): ResponseInterface
    {
        $expected = $this->config->get('DEPLOY_TOKEN');
        if ($expected === '') {
            throw new HttpNotFoundException($request);
        }
        if (!hash_equals($expected, $request->getHeaderLine('X-Deploy-Token'))) {
            return $this->json($response->withStatus(403), ['error' => 'jeton refusé']);
        }
        $step = (string) (((array) $request->getParsedBody())['step'] ?? '');
        @set_time_limit(120);
        try {
            $result = $demo()->run($step);
        } catch (\InvalidArgumentException $e) {
            return $this->json($response->withStatus(400), ['error' => $e->getMessage(), 'steps' => \App\Common\Demo\DemoContent::steps()]);
        } catch (\Throwable $e) {
            return $this->json($response->withStatus(500), ['error' => $e->getMessage()]);
        }
        foreach ($this->cacheDirs as $dir) {
            self::clear($dir);
        }

        return $this->json($response, ['step' => $step] + $result);
    }

    /** Sauvegarde à la demande (POST /_deploy/backup) : même jeton ; le fichier reste sur le serveur, hors web. */
    public function backup(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $expected = $this->config->get('DEPLOY_TOKEN');
        if ($expected === '' || $this->backup === null) {
            throw new HttpNotFoundException($request);
        }
        if (!hash_equals($expected, $request->getHeaderLine('X-Deploy-Token'))) {
            return $this->json($response->withStatus(403), ['error' => 'jeton refusé']);
        }
        @set_time_limit(300);
        try {
            $backup = ($this->backup)();
            $file = $backup->dump();
        } catch (\Throwable $e) {
            return $this->json($response->withStatus(500), ['error' => $e->getMessage()]);
        }

        return $this->json($response, ['backup' => basename($file), 'bytes' => filesize($file), 'kept' => array_map('basename', $backup->files())]);
    }

    /** Vide un dossier sans le supprimer (garde .gitkeep). */
    public static function clear(string $dir): void
    {
        if ($dir === '' || !is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $file) {
            if ($file->getFilename() === '.gitkeep') {
                continue;
            }
            $file->isDir() && !$file->isLink() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
    }

    /** @param array<string, mixed> $data */
    private function json(ResponseInterface $response, array $data): ResponseInterface
    {
        $response->getBody()->write((string) json_encode($data, JSON_UNESCAPED_UNICODE));

        return $response->withHeader('Content-Type', 'application/json; charset=utf-8');
    }
}
