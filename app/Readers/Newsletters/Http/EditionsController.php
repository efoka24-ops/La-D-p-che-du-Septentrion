<?php

declare(strict_types=1);

namespace App\Readers\Newsletters\Http;

use App\Common\Auth\CurrentUser;
use App\Common\Clock;
use App\Common\Http\BackOfficeView;
use App\Common\Http\Session;
use App\Common\Time;
use App\Readers\Newsletters\Editions;
use App\Readers\Newsletters\NewsletterRefused;
use App\Readers\Newsletters\Newsletters;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpNotFoundException;

/** Écran Lettres du back-office (T082) : composition de la lettre du matin, aperçu, programmation à 7 h, suivi des envois. */
final class EditionsController
{
    public function __construct(private BackOfficeView $view, private Editions $editions, private Newsletters $newsletters, private Session $session, private Clock $clock)
    {
    }

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->view->render($request, $response, 'redaction/lettres.twig', [
            'editions' => $this->editions->recent(),
            'counts' => $this->newsletters->counts(),
            'lists' => $this->newsletters->lists('fr'),
            'labels' => Editions::LABELS,
            'candidates' => $this->editions->candidates(),
            'tomorrow' => Time::local($this->clock->stamp($this->clock->now()->modify('+1 day')), 'Y-m-d'),
        ]);
    }

    public function store(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->attempt($request, $response, function (CurrentUser $user, array $body) {
            $id = $this->editions->compose($user, $body);
            if (($body['action'] ?? '') === 'programmer') {
                $this->editions->schedule($user, $id);

                return [$id, 'Lettre programmée : elle partira à 7 h.'];
            }

            return [$id, 'Brouillon de lettre enregistré.'];
        });
    }

    /** @param array<string, string> $args */
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $edition = $this->editions->find((int) $args['id']) ?? throw new HttpNotFoundException($request);
        $lang = ($request->getQueryParams()['langue'] ?? 'fr') === 'en' ? 'en' : 'fr';

        return $this->view->render($request, $response->withHeader('Cache-Control', 'no-store'), 'redaction/lettre.twig', [
            'edition' => $edition,
            'labels' => Editions::LABELS,
            'selected' => $this->editions->articleIds($edition),
            'candidates' => $this->editions->candidates(),
            'date' => Time::local($edition['send_at'], 'Y-m-d'),
            'editable' => $edition['kind'] === 'matin' && in_array($edition['status'], ['brouillon', 'programmee'], true),
            'preview' => $this->editions->preview((int) $edition['id'], $lang),
            'preview_lang' => $lang,
        ]);
    }

    /** @param array<string, string> $args */
    public function update(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->attempt($request, $response, function (CurrentUser $user, array $body) use ($args) {
            $id = (int) $args['id'];
            match ((string) ($body['action'] ?? 'enregistrer')) {
                'annuler' => $this->editions->cancel($user, $id),
                'programmer' => [$this->editions->update($user, $id, $body), $this->editions->schedule($user, $id)],
                default => $this->editions->update($user, $id, $body),
            };

            return [$id, match ((string) ($body['action'] ?? '')) {
                'annuler' => 'Lettre annulée.',
                'programmer' => 'Lettre programmée : elle partira à 7 h.',
                default => 'Lettre enregistrée.',
            }];
        }, (int) $args['id']);
    }

    /** @param callable(CurrentUser, array<string, mixed>): array{0: int, 1: string} $action */
    private function attempt(ServerRequestInterface $request, ResponseInterface $response, callable $action, ?int $id = null): ResponseInterface
    {
        /** @var CurrentUser $user */
        $user = $request->getAttribute('user');
        try {
            [$id, $message] = $action($user, (array) $request->getParsedBody());
            $this->session->flash($message, 'success');
        } catch (NewsletterRefused $e) {
            if ($e->getCode() === 403) {
                throw new HttpForbiddenException($request, $e->getMessage());
            }
            if ($e->getCode() === 404) {
                throw new HttpNotFoundException($request);
            }
            $this->session->flash($e->getMessage(), 'error');
        }

        return $response->withStatus(303)->withHeader('Location', $id ? "/redaction/lettres/$id" : '/redaction/lettres');
    }
}
