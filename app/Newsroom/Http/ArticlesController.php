<?php

declare(strict_types=1);

namespace App\Newsroom\Http;

use App\Common\Auth\CurrentUser;
use App\Common\Http\BackOfficeView;
use App\Common\Rbac\SectionAccess;
use App\Newsroom\Articles\ArticleRefused;
use App\Newsroom\Articles\Articles;
use App\Newsroom\Articles\Status;
use PDO;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpForbiddenException;

/** Liste des articles (écran BO-Articles) et création d'un article. */
final class ArticlesController
{
    /** Onglets de la liste, dans l'ordre du prototype. */
    public const TABS = ['' => 'Tous', 'publie' => 'Publiés', 'relecture' => 'En relecture', 'propose' => 'Proposés', 'valide' => 'Validés', 'programme' => 'Programmés', 'brouillon' => 'Brouillons', 'depublie' => 'Dépubliés', 'corbeille' => 'Corbeille'];

    public function __construct(private BackOfficeView $view, private Articles $articles, private SectionAccess $access, private PDO $pdo)
    {
    }

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        /** @var CurrentUser $user */
        $user = $request->getAttribute('user');
        $query = $request->getQueryParams();
        $status = (string) ($query['statut'] ?? '');
        $status = array_key_exists($status, self::TABS) ? $status : '';
        $filters = ['status' => $status, 'section' => (int) ($query['rubrique'] ?? 0), 'q' => (string) ($query['q'] ?? '')];

        return $this->view->render($request, $response, 'redaction/articles.twig', [
            'rows' => $this->articles->listFor($user, $filters),
            'tabs' => self::TABS,
            'counts' => $this->articles->countsFor($user),
            'status' => $status,
            'filters' => $filters,
            'sections' => $this->sectionsFor($user),
            'labels' => Status::LABELS,
            'can_write' => $user->can('editorial.write'),
            'can_publish' => $user->can('editorial.publish'),
        ]);
    }

    public function create(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        /** @var CurrentUser $user */
        $user = $request->getAttribute('user');

        return $this->view->render($request, $response, 'redaction/article-nouveau.twig', ['sections' => $this->sectionsFor($user)]);
    }

    public function store(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        /** @var CurrentUser $user */
        $user = $request->getAttribute('user');
        $body = (array) $request->getParsedBody();
        try {
            $id = $this->articles->create($user, (int) ($body['section_id'] ?? 0));
        } catch (ArticleRefused $e) {
            if ($e->getCode() === 403) {
                throw new HttpForbiddenException($request, $e->getMessage());
            }

            return $this->view->render($request, $response->withStatus(422), 'redaction/article-nouveau.twig', ['sections' => $this->sectionsFor($user), 'error' => $e->getMessage()]);
        }

        return $response->withStatus(302)->withHeader('Location', "/redaction/articles/$id");
    }

    /** @return list<array<string, mixed>> rubriques où le compte peut écrire, sous-rubriques sous leur parente */
    private function sectionsFor(CurrentUser $user): array
    {
        $rows = $this->pdo->query('SELECT s.id, s.name_fr, s.parent_id, p.name_fr AS parent_name FROM sections s LEFT JOIN sections p ON p.id = s.parent_id ORDER BY COALESCE(p.menu_order, s.menu_order), COALESCE(p.id, s.id), s.parent_id IS NOT NULL, s.menu_order, s.name_fr')->fetchAll();

        return array_values(array_filter($rows, fn ($s) => $this->access->allows($user, (int) $s['id'])));
    }
}
