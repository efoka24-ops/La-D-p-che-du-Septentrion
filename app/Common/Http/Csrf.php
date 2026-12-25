<?php

declare(strict_types=1);

namespace App\Common\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Response;

/**
 * Refuse tout envoi de formulaire sans le jeton de la session.
 * Exemptés : les appels machine authentifiés autrement (déploiement, webhooks signés).
 */
final class Csrf implements MiddlewareInterface
{
    /** @param list<string> $exemptPrefixes */
    public function __construct(private Session $session, private array $exemptPrefixes = ['/_deploy/', '/webhooks/'])
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = $request->getUri()->getPath();
        foreach ($this->exemptPrefixes as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return $handler->handle($request);
            }
        }
        if (in_array($request->getMethod(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            $body = (array) $request->getParsedBody();
            $sent = (string) ($body['_csrf'] ?? $request->getHeaderLine('X-CSRF-Token'));
            $expected = (string) $this->session->get('_csrf', '');
            if ($expected === '' || !hash_equals($expected, $sent)) {
                $response = new Response(403);
                $response->getBody()->write('Formulaire expiré : rechargez la page et recommencez.');

                return $response->withHeader('Content-Type', 'text/plain; charset=utf-8');
            }
        }

        return $handler->handle($request);
    }
}
