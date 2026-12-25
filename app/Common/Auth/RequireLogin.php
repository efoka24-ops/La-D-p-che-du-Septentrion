<?php

declare(strict_types=1);

namespace App\Common\Auth;

use App\Common\Clock;
use App\Common\Http\Session;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Back-office réservé aux comptes connectés et actifs. Pose l'attribut « user » (CurrentUser).
 * La session se ferme après 4 heures sans activité.
 */
final class RequireLogin implements MiddlewareInterface
{
    public const IDLE = '-4 hours';

    public function __construct(
        private Session $session,
        private Users $users,
        private Clock $clock,
        private ResponseFactoryInterface $responses,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $id = $this->session->get('user_id');
        $lastSeen = (string) $this->session->get('last_seen', '');
        $user = is_int($id) ? $this->users->current($id) : null;

        if ($user === null || !$user->isActive() || $lastSeen < $this->clock->stamp($this->clock->now()->modify(self::IDLE))) {
            if ($id !== null) {
                $this->session->clear();
                $this->session->flash('Votre session a pris fin. Reconnectez-vous.', 'warning');
            }

            return $this->responses->createResponse(302)->withHeader('Location', '/redaction/connexion');
        }
        $this->session->set('last_seen', $this->clock->stamp());

        return $handler->handle($request->withAttribute('user', $user))
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }
}
