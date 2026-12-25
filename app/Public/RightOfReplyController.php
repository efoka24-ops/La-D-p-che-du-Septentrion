<?php

declare(strict_types=1);

namespace App\Public;

use App\Newsroom\Articles\ArticleRefused;
use App\Newsroom\Corrections\RightOfReply;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;

/**
 * Formulaire public de droit de réponse (US9 scénarios 2 et 3, V2). Texte brut, 5 000 caractères au plus ;
 * un champ piège invisible écarte les robots sans rien enregistrer. Jamais mis en cache.
 */
final class RightOfReplyController
{
    public const PATHS = ['fr' => '/droit-de-reponse', 'en' => '/en/right-of-reply'];

    public function __construct(private Twig $view, private RightOfReply $replies, private Listings $listings)
    {
    }

    public function form(ServerRequestInterface $request, ResponseInterface $response, string $lang): ResponseInterface
    {
        $article = (string) ($request->getQueryParams()['article'] ?? '');

        return $this->render($response, $lang, ['values' => ['article_url' => RightOfReply::line($article, 500)]]);
    }

    public function submit(ServerRequestInterface $request, ResponseInterface $response, string $lang): ResponseInterface
    {
        $body = (array) $request->getParsedBody();
        if (trim((string) ($body['site'] ?? '')) !== '') {
            return $this->render($response, $lang, ['sent' => true]); // robot : rien n'est enregistré
        }
        try {
            $id = $this->replies->receive($body, $lang);
        } catch (ArticleRefused $e) {
            $values = array_map(fn ($v) => is_string($v) ? mb_substr($v, 0, RightOfReply::MAX + 100) : '', array_intersect_key($body, array_flip(['name', 'email', 'phone', 'article_url', 'body'])));

            return $this->render($response->withStatus(422), $lang, ['error' => $e->getMessage(), 'values' => $values]);
        }

        return $this->render($response, $lang, ['sent' => true, 'due' => $this->replies->find($id)['due_local'] ?? '']);
    }

    /** @param array<string, mixed> $data */
    private function render(ResponseInterface $response, string $lang, array $data): ResponseInterface
    {
        return $this->view->render($response->withHeader('Cache-Control', 'no-store')->withHeader('X-Robots-Tag', 'noindex'), 'public/droit-de-reponse.twig', $data + [
            'lang' => $lang,
            'sections' => $this->listings->menu($lang),
            'alternates' => self::PATHS,
            'max' => RightOfReply::MAX,
            'sent' => false,
            'error' => '',
            'due' => '',
            'values' => [],
        ]);
    }
}
