<?php

declare(strict_types=1);

namespace App\Common\Http;

use App\Common\Features;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Exception\HttpNotFoundException;

/** Rend une route invisible (404) tant que son jalon n'est pas livré. */
final class FeatureGate implements MiddlewareInterface
{
    public function __construct(private Features $features, private string $milestone)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!$this->features->enabled($this->milestone)) {
            throw new HttpNotFoundException($request);
        }

        return $handler->handle($request);
    }
}
