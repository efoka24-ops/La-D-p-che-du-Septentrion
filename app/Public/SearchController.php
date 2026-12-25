<?php

declare(strict_types=1);

namespace App\Public;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;

/** Page de recherche (T057), jamais mise en cache. */
final class SearchController
{
    public function __construct(private Twig $view, private Search $search, private Listings $listings)
    {
    }

    public function index(ServerRequestInterface $request, ResponseInterface $response, string $lang): ResponseInterface
    {
        $q = $request->getQueryParams();
        $query = mb_substr(trim((string) ($q['q'] ?? '')), 0, 120);
        $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($q['du'] ?? '')) ? (string) $q['du'] : '';
        $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($q['au'] ?? '')) ? (string) $q['au'] : '';
        $page = max(1, (int) ($q['page'] ?? 1));
        $result = $query === '' ? null : $this->search->search($lang, $query, $from, $to, $page);
        $base = Urls::page($lang, 'recherche');
        $params = array_filter(['q' => $query, 'du' => $from, 'au' => $to]);

        return $this->view->render($response->withHeader('Cache-Control', 'no-store'), 'public/recherche.twig', [
            'lang' => $lang,
            'sections' => $this->listings->menu($lang),
            'query' => $query,
            'from' => $from,
            'to' => $to,
            'too_short' => $query !== '' && Search::words($query) === [],
            'result' => $result,
            'page' => $page,
            'next_page' => $result && $result['total'] > $page * Search::PER_PAGE ? $base . '?' . http_build_query($params + ['page' => $page + 1]) : null,
            'previous_page' => $page > 1 ? $base . '?' . http_build_query($params + ['page' => $page - 1]) : null,
            'alternates' => ['fr' => Urls::page('fr', 'recherche'), 'en' => Urls::page('en', 'recherche')],
        ]);
    }
}
