<?php

declare(strict_types=1);

namespace App\Readers\Comments\Http;

use App\Common\Auth\CurrentUser;
use App\Common\Http\BackOfficeView;
use App\Common\Http\Session;
use App\Readers\Comments\CommentRefused;
use App\Readers\Comments\Comments;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpForbiddenException;

/** File de modération des commentaires (T079) : modérateur, secrétariat et rédacteur en chef. */
final class ModerationController
{
    public function __construct(private BackOfficeView $view, private Comments $comments, private Session $session)
    {
    }

    /** @param array<string, string> $args */
    public function index(ServerRequestInterface $request, ResponseInterface $response, array $args = []): ResponseInterface
    {
        /** @var CurrentUser $user */
        $user = $request->getAttribute('user');
        $status = (string) ($request->getQueryParams()['statut'] ?? Comments::PENDING);
        $status = in_array($status, Comments::STATUSES, true) ? $status : Comments::PENDING;

        return $this->view->render($request, $response->withHeader('Cache-Control', 'no-store'), 'redaction/commentaires.twig', [
            'comments' => $this->comments->queue($user, $status),
            'status' => $status,
            'labels' => Comments::LABELS,
            'counts' => $this->comments->counts(),
            'mode' => $this->comments->mode(),
            'can_moderate' => $user->can('comments.moderate'),
            'can_configure' => $user->can('editorial.publish'),
            'threshold' => Comments::REPORT_THRESHOLD,
        ]);
    }

    /** @param array<string, string> $args */
    public function act(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $body = (array) $request->getParsedBody();

        return $this->attempt($request, $response, function (CurrentUser $user) use ($args, $body) {
            $this->comments->moderate($user, (int) $args['id'], $args['action'], (string) ($body['reason'] ?? ''));

            return $args['action'] === 'publier' ? 'Commentaire publié.' : 'Commentaire refusé.';
        }, (string) ($body['statut'] ?? ''));
    }

    /** @param array<string, string> $args */
    public function settings(ServerRequestInterface $request, ResponseInterface $response, array $args = []): ResponseInterface
    {
        $body = (array) $request->getParsedBody();

        return $this->attempt($request, $response, function (CurrentUser $user) use ($body) {
            $this->comments->setMode($user, (string) ($body['mode'] ?? ''));

            return $this->comments->mode() === Comments::AFTER
                ? 'Les commentaires paraissent maintenant dès leur envoi ; la modération intervient après.'
                : 'Les commentaires attendent maintenant la modération avant de paraître.';
        });
    }

    /** @param array<string, string> $args */
    public function article(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $body = (array) $request->getParsedBody();

        return $this->attempt($request, $response, function (CurrentUser $user) use ($args, $body) {
            $open = ($body['open'] ?? '') === '1';
            $this->comments->setOpen($user, (int) $args['id'], $open);

            return $open ? 'Commentaires rouverts pour cet article.' : 'Commentaires fermés pour cet article.';
        }, (string) ($body['statut'] ?? ''));
    }

    /** @param callable(CurrentUser): string $action */
    private function attempt(ServerRequestInterface $request, ResponseInterface $response, callable $action, string $status = ''): ResponseInterface
    {
        /** @var CurrentUser $user */
        $user = $request->getAttribute('user');
        try {
            $this->session->flash($action($user), 'success');
        } catch (CommentRefused $e) {
            if ($e->getCode() === 403) {
                throw new HttpForbiddenException($request, $e->getMessage());
            }
            $this->session->flash($e->getMessage(), 'error');
        }
        $back = '/redaction/commentaires' . (in_array($status, Comments::STATUSES, true) ? '?statut=' . $status : '');

        return $response->withStatus(303)->withHeader('Location', $back);
    }
}
