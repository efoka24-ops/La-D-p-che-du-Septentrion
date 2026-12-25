<?php

declare(strict_types=1);

namespace App\Newsroom\Http;

use App\Common\Auth\CurrentUser;
use App\Common\Http\BackOfficeView;
use App\Common\Http\Session;
use App\Newsroom\Articles\ArticleRefused;
use App\Newsroom\Sections\Sections;
use App\Newsroom\Taxonomy\Tags;
use PDO;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpForbiddenException;

/** Écran BO-Rubriques (T041) : rubriques, sous-rubriques, ordre du menu et mots-clés. */
final class SectionsController
{
    private const BACK = '/redaction/rubriques';

    public function __construct(private BackOfficeView $view, private Sections $sections, private Tags $tags, private PDO $pdo, private Session $session)
    {
    }

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $tree = $this->sections->tree();
        foreach ($tree as &$top) {
            $top['url_fr'] = $this->sections->url((int) $top['id'], 'fr');
            foreach ($top['children'] as &$child) {
                $child['url_fr'] = $this->sections->url((int) $child['id'], 'fr');
            }
        }
        unset($top, $child);

        return $this->view->render($request, $response, 'redaction/rubriques.twig', [
            'tree' => $tree,
            'managers' => $this->pdo->query("SELECT id, name FROM users WHERE status = 'active' ORDER BY name")->fetchAll(),
            'tags' => $this->tags->all(),
        ]);
    }

    public function store(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->attempt($request, $response, function (CurrentUser $user, array $body) {
            $this->sections->create($user, $body);

            return 'Rubrique créée.';
        });
    }

    /** @param array<string, string> $args */
    public function update(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->attempt($request, $response, function (CurrentUser $user, array $body) use ($args) {
            $this->sections->update($user, (int) $args['id'], $body + ['visible' => '0']);

            return 'Rubrique enregistrée. Les anciennes adresses redirigent vers les nouvelles.';
        });
    }

    public function reorder(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->attempt($request, $response, function (CurrentUser $user, array $body) {
            $order = array_map('intval', array_filter(explode(',', (string) ($body['ordre'] ?? '')), 'is_numeric'));
            $this->sections->reorder($user, $order);

            return 'Ordre du menu enregistré.';
        });
    }

    /** @param array<string, string> $args */
    public function renameTag(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->attempt($request, $response, function (CurrentUser $user, array $body) use ($args) {
            $this->tags->rename($user, (int) $args['id'], $body);

            return 'Mot-clé renommé.';
        });
    }

    public function mergeTags(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->attempt($request, $response, function (CurrentUser $user, array $body) {
            $this->tags->merge($user, (int) ($body['from'] ?? 0), (int) ($body['into'] ?? 0));

            return 'Mots-clés fusionnés.';
        });
    }

    /** @param callable(CurrentUser, array<string, mixed>): string $action */
    private function attempt(ServerRequestInterface $request, ResponseInterface $response, callable $action): ResponseInterface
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

        return $response->withStatus(303)->withHeader('Location', self::BACK);
    }
}
