<?php

declare(strict_types=1);

namespace App\Newsroom\Http;

use App\Common\Auth\CurrentUser;
use App\Common\Http\BackOfficeView;
use App\Common\Http\Session;
use App\Newsroom\Articles\ArticleRefused;
use App\Newsroom\Corrections\RightOfReply;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpNotFoundException;

/** Registre des droits de réponse, tenu par le rédacteur en chef et le directeur de la publication (T077, US9). */
final class RepliesController
{
    public function __construct(private BackOfficeView $view, private RightOfReply $replies, private Session $session)
    {
    }

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->view->render($request, $response->withHeader('Cache-Control', 'no-store'), 'redaction/droits-de-reponse.twig', [
            'replies' => $this->replies->all(),
            'channels' => RightOfReply::CHANNELS,
            'max' => RightOfReply::MAX,
        ]);
    }

    /** @param array<string, string> $args */
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $reply = $this->replies->find((int) $args['id']) ?? throw new HttpNotFoundException($request);

        return $this->view->render($request, $response->withHeader('Cache-Control', 'no-store'), 'redaction/droit-de-reponse.twig', ['reply' => $reply]);
    }

    public function store(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->attempt($request, $response, '/redaction/droits-de-reponse', function (CurrentUser $user, array $body) {
            $id = $this->replies->register($user, $body);

            return ["Demande enregistrée : échéance le {$this->replies->find($id)['due_local']}.", "/redaction/droits-de-reponse/$id"];
        });
    }

    /** @param array<string, string> $args */
    public function act(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $id = (int) $args['id'];
        $back = "/redaction/droits-de-reponse/$id";

        return $this->attempt($request, $response, $back, function (CurrentUser $user, array $body) use ($id, $args, $back) {
            switch ($args['action']) {
                case 'examiner':
                    $this->replies->examine($user, $id);

                    return ['Demande en examen.', $back];
                case 'publier':
                    $this->replies->publish($user, $id);

                    return ['Réponse publiée sous l’article.', $back];
                case 'rattacher':
                    $this->replies->link($user, $id, (int) ($body['article_id'] ?? 0));

                    return ['Demande rattachée à l’article.', $back];
                default:
                    $this->replies->refuse($user, $id, (string) ($body['reason'] ?? ''));

                    return ['Demande refusée ; pensez à répondre au demandeur.', $back];
            }
        });
    }

    /** @param callable(CurrentUser, array<string, mixed>): array{0: string, 1: string} $action */
    private function attempt(ServerRequestInterface $request, ResponseInterface $response, string $back, callable $action): ResponseInterface
    {
        /** @var CurrentUser $user */
        $user = $request->getAttribute('user');
        try {
            [$message, $back] = $action($user, (array) $request->getParsedBody());
            $this->session->flash($message, 'success');
        } catch (ArticleRefused $e) {
            if ($e->getCode() === 403) {
                throw new HttpForbiddenException($request, $e->getMessage());
            }
            $this->session->flash($e->getMessage(), 'error');
        }

        return $response->withStatus(303)->withHeader('Location', $back);
    }
}
