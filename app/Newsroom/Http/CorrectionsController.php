<?php

declare(strict_types=1);

namespace App\Newsroom\Http;

use App\Common\Auth\CurrentUser;
use App\Common\Http\BackOfficeView;
use App\Common\Http\Session;
use App\Newsroom\Articles\ArticleRefused;
use App\Newsroom\Corrections\Corrections;
use PDO;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpNotFoundException;

/** Corrections, errata et mises à jour d'un article ou d'une brève publiés (T076, US9). */
final class CorrectionsController
{
    public function __construct(private BackOfficeView $view, private Corrections $corrections, private PDO $pdo, private Session $session)
    {
    }

    /** @param array<string, string> $args */
    public function article(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        /** @var CurrentUser $user */
        $user = $request->getAttribute('user');
        $id = (int) $args['id'];
        $stmt = $this->pdo->prepare("SELECT a.id, a.status, t.title, (SELECT en.slug FROM article_translations en WHERE en.article_id = a.id AND en.lang = 'en') AS en_slug FROM articles a JOIN article_translations t ON t.article_id = a.id AND t.lang = 'fr' WHERE a.id = ?");
        $stmt->execute([$id]);
        $article = $stmt->fetch() ?: throw new HttpNotFoundException($request);

        return $this->view->render($request, $response->withHeader('Cache-Control', 'no-store'), 'redaction/corrections.twig', [
            'article' => $article,
            'corrections_fr' => $this->corrections->forSubject('article', $id, 'fr'),
            'corrections_en' => $this->corrections->forSubject('article', $id, 'en'),
            'kinds' => Corrections::KINDS,
            'max' => Corrections::MAX,
            'can_add' => $user->can('editorial.review') && $article['status'] === 'publie',
            'bilingual' => $article['en_slug'] !== null,
        ]);
    }

    /** @param array<string, string> $args */
    public function addToArticle(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $id = (int) $args['id'];

        return $this->attempt($request, $response, 'article', $id, "/redaction/articles/$id/corrections");
    }

    /** @param array<string, string> $args */
    public function addToBrief(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->attempt($request, $response, 'brief', (int) $args['id'], '/redaction/fil-info');
    }

    private function attempt(ServerRequestInterface $request, ResponseInterface $response, string $type, int $id, string $back): ResponseInterface
    {
        /** @var CurrentUser $user */
        $user = $request->getAttribute('user');
        $body = (array) $request->getParsedBody();
        try {
            $this->corrections->add($user, $type, $id, $body);
            $this->session->flash('Mention publiée : elle paraît datée sous le contenu, dans les deux langues.', 'success');
        } catch (ArticleRefused $e) {
            if ($e->getCode() === 403) {
                throw new HttpForbiddenException($request, $e->getMessage());
            }
            $this->session->flash($e->getMessage(), 'error');
        }

        return $response->withStatus(303)->withHeader('Location', $back);
    }
}
