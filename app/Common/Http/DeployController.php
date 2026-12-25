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
    /** @param list<string> $cacheDirs dossiers vidés après les migrations (gabarits compilés, pages en cache) */
    public function __construct(private Config $config, private Migrator $migrator, private array $cacheDirs = [])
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
            $applied = $this->migrator->migrate();
        } catch (\RuntimeException $e) {
            return $this->json($response->withStatus(500), ['error' => $e->getMessage()]);
        }

        foreach ($this->cacheDirs as $dir) {
            self::clear($dir);
        }

        return $this->json($response, ['applied' => $applied]);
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
