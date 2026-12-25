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
    public function __construct(private Config $config, private Migrator $migrator)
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

        return $this->json($response, ['applied' => $applied]);
    }

    /** @param array<string, mixed> $data */
    private function json(ResponseInterface $response, array $data): ResponseInterface
    {
        $response->getBody()->write((string) json_encode($data, JSON_UNESCAPED_UNICODE));

        return $response->withHeader('Content-Type', 'application/json; charset=utf-8');
    }
}
