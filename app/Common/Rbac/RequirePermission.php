<?php

declare(strict_types=1);

namespace App\Common\Rbac;

use App\Common\Auth\CurrentUser;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Exception\HttpForbiddenException;

/** Contrôle des droits par route. À placer après RequireLogin (qui pose l'attribut « user »). */
final class RequirePermission implements MiddlewareInterface
{
    public function __construct(private string $permission)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $user = $request->getAttribute('user');
        if (!$user instanceof CurrentUser || !$user->can($this->permission)) {
            throw new HttpForbiddenException($request);
        }

        return $handler->handle($request);
    }
}
