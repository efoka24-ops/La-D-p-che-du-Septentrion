<?php

declare(strict_types=1);

namespace App\Newsroom\Live\Http;

use App\Common\Auth\CurrentUser;
use App\Common\Http\BackOfficeView;
use App\Common\Http\Session;
use App\Newsroom\Live\LiveRefused;
use App\Newsroom\Live\Lives;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpNotFoundException;

/** Écrans du direct dans le back-office (US14) : liste, ouverture, entrées, corrections, bandeau, clôture. */
final class LiveController
{
    public function __construct(private BackOfficeView $view, private Lives $lives, private Session $session)
    {
    }

    /** @param array<string, string> $args */
    public function index(ServerRequestInterface $request, ResponseInterface $response, array $args = []): ResponseInterface
    {
        $lives = $this->lives->all();

        return $this->view->render($request, $response->withHeader('Cache-Control', 'no-store'), 'redaction/direct.twig', [
            'lives' => $lives,
            'open' => array_values(array_filter($lives, fn ($l) => $l['status'] === 'ouvert')),
            'max' => Lives::MAX_TEXT,
        ]);
    }

    /** @param array<string, string> $args */
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $live = $this->lives->find((int) $args['id']) ?? throw new HttpNotFoundException($request);

        return $this->view->render($request, $response->withHeader('Cache-Control', 'no-store'), 'redaction/direct-detail.twig', [
            'live' => $live,
            'entries' => $this->lives->view((int) $live['id'])['entries'],
            'public_url' => Lives::url((int) $live['id'], 'fr'),
            'max' => Lives::MAX_TEXT,
        ]);
    }

    /** @param array<string, string> $args */
    public function store(ServerRequestInterface $request, ResponseInterface $response, array $args = []): ResponseInterface
    {
        $id = null;

        return $this->attempt($request, $response, function (CurrentUser $user, array $body) use (&$id) {
            $id = $this->lives->open($user, $body);

            return 'Direct ouvert. Ajoutez la première entrée ; le rédacteur en chef peut activer le bandeau.';
        }, fn () => $id ? "/redaction/direct/$id" : '/redaction/direct');
    }

    /** @param array<string, string> $args */
    public function entry(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->attempt($request, $response, function (CurrentUser $user, array $body) use ($args) {
            $this->lives->addEntry($user, (int) $args['id'], $body);

            return 'Entrée publiée : elle paraît chez les lecteurs dans les 15 secondes.';
        }, fn (array $body) => ($body['retour'] ?? '') === 'liste' ? '/redaction/direct' : "/redaction/direct/{$args['id']}");
    }

    /** @param array<string, string> $args */
    public function correct(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->attempt($request, $response, function (CurrentUser $user, array $body) use ($args) {
            $this->lives->correctEntry($user, (int) $args['entry'], $body);

            return 'Entrée corrigée : la mention « corrigé à » est affichée.';
        }, fn () => "/redaction/direct/{$args['id']}");
    }

    /** @param array<string, string> $args */
    public function pin(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->attempt($request, $response, function (CurrentUser $user, array $body) use ($args) {
            $pinned = !empty($body['pinned']);
            $this->lives->pin($user, (int) $args['entry'], $pinned);

            return $pinned ? 'Entrée épinglée en tête du direct.' : 'Entrée détachée.';
        }, fn () => "/redaction/direct/{$args['id']}");
    }

    /** @param array<string, string> $args */
    public function banner(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->attempt($request, $response, function (CurrentUser $user, array $body) use ($args) {
            $active = !empty($body['active']);
            $this->lives->setBanner($user, (int) $args['id'], $active);

            return $active ? 'Bandeau « En direct » affiché sur toutes les pages.' : 'Bandeau retiré.';
        }, fn () => "/redaction/direct/{$args['id']}");
    }

    /** @param array<string, string> $args */
    public function close(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->attempt($request, $response, function (CurrentUser $user) use ($args) {
            $this->lives->close($user, (int) $args['id']);

            return 'Direct clos ; le bandeau est retiré.';
        }, fn () => "/redaction/direct/{$args['id']}");
    }

    /**
     * @param callable(CurrentUser, array<string, mixed>): string $action
     * @param callable(array<string, mixed>): string $back
     */
    private function attempt(ServerRequestInterface $request, ResponseInterface $response, callable $action, callable $back): ResponseInterface
    {
        /** @var CurrentUser $user */
        $user = $request->getAttribute('user');
        $body = (array) $request->getParsedBody();
        try {
            $this->session->flash($action($user, $body), 'success');
        } catch (LiveRefused $e) {
            if ($e->getCode() === 403) {
                throw new HttpForbiddenException($request, $e->getMessage());
            }
            if ($e->getCode() === 404) {
                throw new HttpNotFoundException($request);
            }
            $this->session->flash($e->getMessage(), 'error');
        }

        return $response->withStatus(303)->withHeader('Location', $back($body));
    }
}
