<?php

declare(strict_types=1);

namespace App\Readers\Alerts\Http;

use App\Readers\Alerts\Alerts;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpNotFoundException;

/** Inscription et retrait d'un navigateur (appel JSON du script alertes.js, pages sans session). */
final class AlertsController
{
    public function __construct(private Alerts $alerts)
    {
    }

    public function subscribe(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        if (!$this->alerts->enabled()) {
            throw new HttpNotFoundException($request);
        }
        $body = (array) $request->getParsedBody();
        $keys = (array) ($body['keys'] ?? []);
        $ok = $this->alerts->subscribe((string) ($body['endpoint'] ?? ''), (string) ($keys['p256dh'] ?? ''), (string) ($keys['auth'] ?? ''), (string) ($body['lang'] ?? 'fr'));

        return $response->withStatus($ok ? 201 : 422)->withHeader('Cache-Control', 'no-store');
    }

    public function unsubscribe(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        if (!$this->alerts->enabled()) {
            throw new HttpNotFoundException($request);
        }
        $this->alerts->unsubscribe((string) (((array) $request->getParsedBody())['endpoint'] ?? ''));

        return $response->withStatus(204)->withHeader('Cache-Control', 'no-store');
    }
}
