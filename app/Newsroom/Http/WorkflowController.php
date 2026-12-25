<?php

declare(strict_types=1);

namespace App\Newsroom\Http;

use App\Common\Auth\CurrentUser;
use App\Common\Http\BackOfficeView;
use App\Common\Http\Session;
use App\Common\Time;
use App\Newsroom\Articles\ArticleRefused;
use App\Newsroom\Articles\Articles;
use App\Newsroom\Articles\Status;
use App\Newsroom\Workflow;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpNotFoundException;

/** Boutons du circuit (éditeur), actions en lot (liste) et vue mobile « À valider » (BO-Mobile). */
final class WorkflowController
{
    private const MESSAGES = [
        'proposer' => 'Article proposé à la relecture.',
        'relire' => 'Article pris en relecture.',
        'renvoyer' => 'Article renvoyé à son auteur avec le motif.',
        'valider' => 'Article validé.',
        'valider-publier' => 'Article validé puis publié.',
        'programmer' => 'Article programmé.',
        'deprogrammer' => 'Programmation annulée : l’article reste validé.',
        'publier' => 'Article publié.',
        'depublier' => 'Article dépublié. Son adresse affiche désormais l’avis de retrait.',
        'corbeille' => 'Brouillon mis à la corbeille (restaurable 30 jours).',
        'restaurer' => 'Brouillon restauré.',
        'relue' => 'Version marquée relue.',
    ];

    public function __construct(
        private BackOfficeView $view,
        private Workflow $workflow,
        private Articles $articles,
        private Session $session,
    ) {
    }

    public function act(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        /** @var CurrentUser $user */
        $user = $request->getAttribute('user');
        $id = (int) $args['id'];
        $action = (string) $args['action'];
        $body = (array) $request->getParsedBody();
        $article = $this->articles->find($id) ?? throw new HttpNotFoundException($request);
        if (!$this->articles->canRead($user, $article)) {
            throw new HttpForbiddenException($request);
        }
        $back = (string) ($body['retour'] ?? '') === 'mobile' ? '/redaction/mobile' : "/redaction/articles/$id";
        try {
            match ($action) {
                'proposer' => $this->workflow->propose($user, $id),
                'relire' => $this->workflow->startReview($user, $id),
                'renvoyer' => $this->workflow->sendBack($user, $id, (string) ($body['motif'] ?? '')),
                'valider' => $this->workflow->validate($user, $id),
                'valider-publier' => $this->workflow->validateAndPublish($user, $id),
                'programmer' => $this->workflow->schedule($user, $id, Time::toUtc((string) ($body['le'] ?? '')) ?? ''),
                'deprogrammer' => $this->workflow->unschedule($user, $id),
                'publier' => $this->workflow->publish($user, $id),
                'depublier' => $this->workflow->unpublish($user, $id, (string) ($body['motif'] ?? ''), (string) ($body['avis_fr'] ?? ''), (string) ($body['avis_en'] ?? '')),
                'corbeille' => $this->workflow->trash($user, $id),
                'restaurer' => $this->workflow->restoreFromTrash($user, $id),
                'relue' => $this->workflow->markReviewed($user, $id, (string) ($body['lang'] ?? '')),
                default => throw new HttpNotFoundException($request),
            };
            $this->session->flash(self::MESSAGES[$action], 'success');
            if ($action === 'corbeille') {
                $back = '/redaction/articles?statut=brouillon';
            }
        } catch (ArticleRefused $e) {
            $this->session->flash($e->getMessage(), 'error');
        }

        return $response->withStatus(303)->withHeader('Location', $back);
    }

    public function bulk(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        /** @var CurrentUser $user */
        $user = $request->getAttribute('user');
        $body = (array) $request->getParsedBody();
        $ids = array_map('intval', (array) ($body['ids'] ?? []));
        $action = (string) ($body['action'] ?? '');
        $params = ['at' => Time::toUtc((string) ($body['le'] ?? '')) ?? '', 'section_id' => (int) ($body['section_id'] ?? 0)];
        try {
            foreach ($ids as $id) {
                $article = $this->articles->find($id);
                if ($article === null || !$this->articles->canRead($user, $article)) {
                    throw ArticleRefused::forbidden('Un des articles sélectionnés ne vous est pas accessible.');
                }
            }
            $n = $this->workflow->bulk($user, $action, $ids, $params);
            $this->session->flash("$n article(s) traité(s).", 'success');
        } catch (ArticleRefused $e) {
            $this->session->flash($e->getMessage(), 'error');
        }

        $back = (string) ($body['retour'] ?? '');

        return $response->withStatus(303)->withHeader('Location', preg_match('#^/redaction/articles(\?statut=[a-z_]+)?$#', $back) ? $back : '/redaction/articles');
    }

    /** Vue téléphone du secrétariat et du rédacteur en chef : articles à valider, brève express (US16). */
    public function mobile(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        /** @var CurrentUser $user */
        $user = $request->getAttribute('user');
        $queue = [
            ...$this->articles->listFor($user, ['status' => Status::RELECTURE], 30),
            ...$this->articles->listFor($user, ['status' => Status::PROPOSE], 30),
        ];
        foreach ($queue as $i => $row) {
            $queue[$i]['problems'] = $row['status'] === Status::RELECTURE ? $this->workflow->problems($row) : [];
        }

        return $this->view->render($request, $response, 'redaction/mobile.twig', [
            'queue' => $queue,
            'can_publish' => $user->can('editorial.publish'),
            'can_review' => $user->can('editorial.review'),
            'can_brief' => $user->can('briefs.publish'),
            'labels' => Status::LABELS,
        ]);
    }
}
