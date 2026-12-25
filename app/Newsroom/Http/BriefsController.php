<?php

declare(strict_types=1);

namespace App\Newsroom\Http;

use App\Common\Auth\CurrentUser;
use App\Common\Features;
use App\Common\Http\BackOfficeView;
use App\Common\Http\Session;
use App\Newsroom\Articles\ArticleRefused;
use App\Newsroom\Briefs\Briefs;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpForbiddenException;

/** Écran BO-FilInfo et Brève express du back-office mobile (T045). */
final class BriefsController
{
    public function __construct(private BackOfficeView $view, private Briefs $briefs, private Features $features, private Session $session)
    {
    }

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        /** @var CurrentUser $user */
        $user = $request->getAttribute('user');
        $status = (string) ($request->getQueryParams()['statut'] ?? '');
        $delay = $this->briefs->averageDelay();

        return $this->view->render($request, $response, 'redaction/fil-info.twig', [
            'briefs' => $this->briefs->listFor($user, $status),
            'status' => $status,
            'labels' => Briefs::LABELS,
            'max' => Briefs::MAX,
            'can_publish' => $user->can('briefs.publish'),
            'show_notify' => $this->features->enabled(Features::V2) && $user->can('editorial.publish'),
            'delay' => $delay === null ? null : (int) round($delay),
        ]);
    }

    /** Création depuis l'écran Fil info ou la Brève express ; « action » : brouillon, proposer ou publier. */
    public function store(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->attempt($request, $response, function (CurrentUser $user, array $body) {
            $action = (string) ($body['action'] ?? 'brouillon');
            $id = $this->briefs->create($user, $this->fields($body, $user));
            if ($action === 'proposer') {
                $this->briefs->propose($user, $id);

                return 'Brève proposée au secrétariat de rédaction.';
            }
            if ($action === 'publier') {
                try {
                    $this->briefs->publish($user, $id);
                } catch (ArticleRefused $e) {
                    $this->briefs->trash($user, $id); // rien ne reste à moitié fait : la saisie est à reprendre
                    throw $e;
                }

                return 'Brève publiée : elle paraît sur l’accueil.';
            }

            return 'Brouillon de brève enregistré.';
        });
    }

    /** @param array<string, string> $args */
    public function update(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->attempt($request, $response, function (CurrentUser $user, array $body) use ($args) {
            $this->briefs->update($user, (int) $args['id'], $this->fields($body, $user));

            return 'Brève enregistrée.';
        });
    }

    /** @param array<string, string> $args */
    public function act(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->attempt($request, $response, function (CurrentUser $user, array $body) use ($args) {
            $id = (int) $args['id'];
            switch ($args['action']) {
                case 'proposer':
                    $this->briefs->propose($user, $id);

                    return 'Brève proposée.';
                case 'publier':
                    $this->briefs->publish($user, $id);

                    return 'Brève publiée.';
                case 'retirer':
                    $this->briefs->unpublish($user, $id, (string) ($body['reason'] ?? ''));

                    return 'Brève retirée du fil.';
                default:
                    $this->briefs->trash($user, $id);

                    return 'Brève supprimée.';
            }
        });
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function fields(array $body, ?CurrentUser $user = null): array
    {
        $fields = array_intersect_key($body, array_flip(['text_fr', 'text_en', 'source', 'section_id']));
        // « Envoyer une notification » : rédacteur en chef seul, à partir de la V2 (US11, scénario 4)
        if ($this->features->enabled(Features::V2) && $user?->can('editorial.publish')) {
            $fields['notify'] = $body['notify'] ?? '';
        }

        return $fields;
    }

    /** @param callable(CurrentUser, array<string, mixed>): string $action */
    private function attempt(ServerRequestInterface $request, ResponseInterface $response, callable $action): ResponseInterface
    {
        /** @var CurrentUser $user */
        $user = $request->getAttribute('user');
        $body = (array) $request->getParsedBody();
        $back = ($body['retour'] ?? '') === 'mobile' ? '/redaction/mobile' : '/redaction/fil-info';
        try {
            $this->session->flash($action($user, $body), 'success');
        } catch (ArticleRefused $e) {
            if ($e->getCode() === 403 && $back !== '/redaction/mobile') {
                throw new HttpForbiddenException($request, $e->getMessage());
            }
            $this->session->flash($e->getMessage(), 'error');
        }

        return $response->withStatus(303)->withHeader('Location', $back);
    }
}
