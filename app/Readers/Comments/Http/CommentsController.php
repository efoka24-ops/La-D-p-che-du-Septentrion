<?php

declare(strict_types=1);

namespace App\Readers\Comments\Http;

use App\Common\Http\Session;
use App\Public\ArticleUrls;
use App\Public\Urls;
use App\Readers\Accounts\Http\AccountController;
use App\Readers\Accounts\ReaderUrls;
use App\Readers\Comments\CommentRefused;
use App\Readers\Comments\Comments;
use PDO;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpNotFoundException;
use Slim\Views\Twig;

/**
 * Commentaires côté lecteurs (T079). La page article reste en cache HTML : les commentaires publiés
 * et le formulaire arrivent dans un fragment à part, en no-store, chargé par site.js après le texte.
 * Publier un commentaire ne touche donc jamais au cache des pages (constitution IV).
 */
final class CommentsController
{
    public function __construct(private Twig $view, private Comments $comments, private Session $session, private PDO $pdo, private ArticleUrls $urls)
    {
    }

    /** @param array<string, string> $args */
    public function fragment(ServerRequestInterface $request, ResponseInterface $response, array $args, string $lang): ResponseInterface
    {
        $articleId = $this->publishedArticle($request, (int) $args['id']);
        $reader = $this->reader();
        $verified = $reader !== null && $reader['email_verified_at'] !== null && $reader['phone_verified_at'] !== null;
        $base = Urls::prefix($lang) . ($lang === 'en' ? '/comments' : '/commentaires');

        return $this->view->render(
            $response->withHeader('Cache-Control', 'no-store')->withHeader('X-Robots-Tag', 'noindex, nofollow'),
            'public/_commentaires-liste.twig',
            [
                'lang' => $lang,
                'comments' => $this->comments->published($articleId, $lang),
                'open' => $this->comments->isOpen($articleId),
                'mode' => $this->comments->mode(),
                'reader' => $reader,
                'verified' => $verified,
                'token' => $reader !== null ? $this->comments->formToken() : '',
                'draft' => $reader !== null ? (string) $this->session->get('comment_draft', '') : '',
                'flash' => $reader !== null ? $this->session->takeFlash() : [],
                'post_url' => "$base/$articleId",
                'report_url' => $base . ($lang === 'en' ? '/report/' : '/signalement/'),
                'reader_urls' => ReaderUrls::all($lang),
                'max' => Comments::MAX,
            ]
        );
    }

    /** @param array<string, string> $args */
    public function store(ServerRequestInterface $request, ResponseInterface $response, array $args, string $lang): ResponseInterface
    {
        $articleId = $this->publishedArticle($request, (int) $args['id']);
        $body = (array) $request->getParsedBody();
        $en = $lang === 'en';
        try {
            $status = $this->comments->post($this->readerId(), $articleId, $lang, $body);
            $this->session->remove('comment_draft');
            $this->session->flash($status === Comments::PUBLISHED
                ? ($en ? 'Your comment is published.' : 'Votre commentaire est publié.')
                : ($en ? 'Thank you: your comment will appear once a moderator has read it.' : 'Merci : votre commentaire paraîtra après relecture par la modération.'), 'success');
        } catch (CommentRefused $e) {
            $this->session->set('comment_draft', mb_substr(Comments::clean((string) ($body['body'] ?? '')), 0, Comments::MAX + 100));
            $this->session->flash($e->messageIn($lang), 'error');
        }

        return $this->back($response, $articleId, $lang);
    }

    /** @param array<string, string> $args */
    public function report(ServerRequestInterface $request, ResponseInterface $response, array $args, string $lang): ResponseInterface
    {
        $comment = $this->comments->find((int) $args['id']) ?? throw new HttpNotFoundException($request);
        $articleId = (int) $comment['article_id'];
        try {
            $this->comments->report($this->readerId(), (int) $comment['id'], (string) (((array) $request->getParsedBody())['reason'] ?? ''));
            $this->session->flash($lang === 'en' ? 'Thank you: the comment has been reported to the moderators.' : 'Merci : le commentaire est signalé à la modération.', 'success');
        } catch (CommentRefused $e) {
            $this->session->flash($e->messageIn($lang), 'error');
        }

        return $this->back($response, $articleId, $lang);
    }

    private function publishedArticle(ServerRequestInterface $request, int $id): int
    {
        $stmt = $this->pdo->prepare("SELECT id FROM articles WHERE id = ? AND status = 'publie'");
        $stmt->execute([$id]);

        return (int) ($stmt->fetchColumn() ?: throw new HttpNotFoundException($request));
    }

    private function back(ResponseInterface $response, int $articleId, string $lang): ResponseInterface
    {
        $url = $this->urls->forArticle($articleId)["article:$articleId:$lang"] ?? Urls::home($lang);

        return $response->withStatus(303)->withHeader('Location', $url . '#commentaires')->withHeader('Cache-Control', 'no-store');
    }

    private function readerId(): ?int
    {
        $id = $this->session->get(AccountController::SESSION_KEY);

        return is_int($id) ? $id : null;
    }

    /** @return array<string, mixed>|null */
    private function reader(): ?array
    {
        $id = $this->readerId();
        if ($id === null) {
            return null;
        }
        $stmt = $this->pdo->prepare("SELECT id, name, email_verified_at, phone_verified_at FROM readers WHERE id = ? AND status = 'actif'");
        $stmt->execute([$id]);

        return $stmt->fetch() ?: null;
    }
}
