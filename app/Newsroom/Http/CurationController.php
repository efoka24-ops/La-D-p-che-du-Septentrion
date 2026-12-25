<?php

declare(strict_types=1);

namespace App\Newsroom\Http;

use App\Common\Auth\CurrentUser;
use App\Common\Http\BackOfficeView;
use App\Common\Http\Session;
use App\Newsroom\Articles\ArticleRefused;
use App\Newsroom\FrontPage;
use App\Newsroom\Sections\Sections;
use App\Newsroom\Taxonomy\Authors;
use App\Newsroom\Taxonomy\Dossiers;
use App\Public\Listings;
use PDO;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpNotFoundException;

/** Composition de la une (T042), dossiers (T041) et pages d'auteur. */
final class CurationController
{
    public function __construct(
        private BackOfficeView $view,
        private FrontPage $front,
        private Dossiers $dossiers,
        private Authors $authors,
        private Sections $sections,
        private Listings $listings,
        private PDO $pdo,
        private Session $session,
    ) {
    }

    // La une

    public function front(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->view->render($request, $response, 'redaction/une.twig', [
            'slots' => $this->front->slots(),
            'candidates' => $this->listings->cards('fr', limit: 60),
            'max' => FrontPage::MAX,
        ]);
    }

    public function composeFront(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->attempt($request, $response, '/redaction/une', function (CurrentUser $user, array $body) {
            $ids = (array) ($body['article_id'] ?? []);
            $from = (array) ($body['show_from'] ?? []);
            $until = (array) ($body['show_until'] ?? []);
            $slots = [];
            foreach (array_values($ids) as $i => $id) {
                $slots[] = ['article_id' => (int) $id, 'show_from' => (string) ($from[$i] ?? ''), 'show_until' => (string) ($until[$i] ?? '')];
            }
            $this->front->compose($user, $slots);

            return 'Une enregistrée : l’accueil est à jour.';
        });
    }

    // Dossiers

    public function dossiers(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->view->render($request, $response, 'redaction/dossiers.twig', [
            'dossiers' => $this->dossiers->all(),
            'sections' => $this->sections->tree(),
        ]);
    }

    public function createDossier(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->attempt($request, $response, '/redaction/dossiers', function (CurrentUser $user, array $body) {
            $this->dossiers->create($user, $body);

            return 'Dossier créé. Ouvrez-le pour y rattacher des articles.';
        });
    }

    /** @param array<string, string> $args */
    public function dossier(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $dossier = $this->dossiers->find((int) $args['id']) ?? throw new HttpNotFoundException($request);
        $attached = $this->dossiers->articleIds((int) $dossier['id']);
        $titles = [];
        if ($attached !== []) {
            $stmt = $this->pdo->prepare("SELECT a.id, a.status, t.title FROM articles a LEFT JOIN article_translations t ON t.article_id = a.id AND t.lang = 'fr' WHERE a.id IN (" . implode(',', $attached) . ')');
            $stmt->execute();
            foreach ($stmt->fetchAll() as $row) {
                $titles[(int) $row['id']] = $row;
            }
        }

        return $this->view->render($request, $response, 'redaction/dossier.twig', [
            'dossier' => $dossier,
            'attached' => array_values(array_filter(array_map(fn ($id) => $titles[$id] ?? null, $attached))),
            'candidates' => $this->listings->cards('fr', limit: 60),
            'sections' => $this->sections->tree(),
        ]);
    }

    /** @param array<string, string> $args */
    public function updateDossier(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $id = (int) $args['id'];

        return $this->attempt($request, $response, "/redaction/dossiers/$id", function (CurrentUser $user, array $body) use ($id) {
            $this->dossiers->update($user, $id, $body + ['visible' => '0']);
            $this->dossiers->setArticles($user, $id, (array) ($body['article_id'] ?? []));

            return 'Dossier enregistré.';
        });
    }

    // Auteurs

    public function authorsIndex(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->view->render($request, $response, 'redaction/auteurs.twig', [
            'authors' => $this->authors->all(),
            'users' => $this->pdo->query("SELECT id, name FROM users WHERE status = 'active' ORDER BY name")->fetchAll(),
        ]);
    }

    public function createAuthor(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->attempt($request, $response, '/redaction/auteurs', function (CurrentUser $user, array $body) {
            $this->authors->create($user, $body);

            return 'Auteur ajouté.';
        });
    }

    /** @param array<string, string> $args */
    public function updateAuthor(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->attempt($request, $response, '/redaction/auteurs', function (CurrentUser $user, array $body) use ($args) {
            $this->authors->update($user, (int) $args['id'], $body);

            return 'Auteur enregistré.';
        });
    }

    /** @param callable(CurrentUser, array<string, mixed>): string $action */
    private function attempt(ServerRequestInterface $request, ResponseInterface $response, string $back, callable $action): ResponseInterface
    {
        /** @var CurrentUser $user */
        $user = $request->getAttribute('user');
        try {
            $this->session->flash($action($user, (array) $request->getParsedBody()), 'success');
        } catch (ArticleRefused $e) {
            if ($e->getCode() === 403) {
                throw new HttpForbiddenException($request, $e->getMessage());
            }
            $this->session->flash($e->getMessage(), 'error');
        }

        return $response->withStatus(303)->withHeader('Location', $back);
    }
}
