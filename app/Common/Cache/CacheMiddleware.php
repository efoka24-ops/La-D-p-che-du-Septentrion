<?php

declare(strict_types=1);

namespace App\Common\Cache;

use App\Common\Http\Session;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Écrit dans le cache les pages publiques servies à un visiteur anonyme, sans paramètres :
 * ni compte du back-office (user_id) ni lecteur connecté (reader_id).
 */
final class CacheMiddleware implements MiddlewareInterface
{
    public function __construct(private PageCache $cache, private Session $session)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);
        if (
            $this->cache->enabled()
            && $request->getMethod() === 'GET'
            && $request->getUri()->getQuery() === ''
            && $response->getStatusCode() === 200
            && str_starts_with($response->getHeaderLine('Content-Type') ?: 'text/html', 'text/html')
            && $response->getHeaderLine('Set-Cookie') === ''
            && !str_contains($response->getHeaderLine('Cache-Control'), 'no-store')
            && !isset($request->getCookieParams()[Session::COOKIE])
            && $this->session->get('user_id') === null
            && $this->session->get('reader_id') === null // lecteur connecté : page personnelle, jamais partagée
        ) {
            $this->cache->store($request->getUri()->getPath(), (string) $response->getBody());
        }

        return $response;
    }
}
