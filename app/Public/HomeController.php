<?php

declare(strict_types=1);

namespace App\Public;

use App\Newsroom\Briefs\Briefs;
use App\Newsroom\FrontPage;
use App\Public\Metrics\Audience;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;

/** Accueil (une, fil info) et page « Tout le fil » ; le reste de l'accueil arrive avec US1. */
final class HomeController
{
    private const WIRE_PAGE = 30;

    private const BLOCKS = 3;

    public function __construct(private Twig $view, private Listings $listings, private FrontPage $front, private Briefs $briefs, private Audience $audience, private ?\PDO $pdo = null)
    {
    }

    public function index(ServerRequestInterface $request, ResponseInterface $response, string $lang): ResponseInterface
    {
        // Sans une composée, les derniers articles de la rédaction (jamais les articles repris, US18)
        $front = $this->front->current($lang) ?: $this->listings->cards($lang, '', "a.origin = 'natif'", [], limit: 4);
        $shown = array_map(fn ($a) => (int) $a['id'], $front);
        [$blocks, $opinions] = $this->sectionBlocks($lang, $shown);
        $page = $this->view->render($response, 'public/home.twig', [
            'lang' => $lang,
            'sections' => $this->listings->menu($lang),
            'front' => $front,
            'blocks' => $blocks,
            'opinions' => $opinions,
            'briefs' => $this->briefs->published($lang, 8),
            'most_read' => $this->audience->mostRead($lang),
        ]);
        $this->briefs->markSeenOnHome(); // SC-009 : délai entre publication et parution

        return $page;
    }

    /** Le fil info, toujours gratuit (US16, scénario 4). */
    public function wire(ServerRequestInterface $request, ResponseInterface $response, string $lang): ResponseInterface
    {
        $page = max(1, (int) ($request->getQueryParams()['page'] ?? 1));
        $briefs = $this->briefs->published($lang, self::WIRE_PAGE + 1, ($page - 1) * self::WIRE_PAGE);

        return $this->view->render($response, 'public/fil-info.twig', [
            'lang' => $lang,
            'sections' => $this->listings->menu($lang),
            'briefs' => array_slice($briefs, 0, self::WIRE_PAGE),
            'next_page' => count($briefs) > self::WIRE_PAGE ? $page + 1 : null,
        ]);
    }
    /**
     * Blocs de rubrique de l'accueil (prototype) : les premières rubriques du menu qui ont des articles,
     * trois titres chacune, et le bloc Opinions à part.
     *
     * @param list<int> $exclude articles déjà à la une
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private function sectionBlocks(string $lang, array $exclude): array
    {
        if ($this->pdo === null) {
            return [[], []];
        }
        $l = $lang === 'en' ? 'en' : 'fr';
        $not = $exclude === [] ? '' : ' AND a.id NOT IN (' . implode(',', array_map('intval', $exclude)) . ')';
        $blocks = [];
        $opinions = [];
        foreach ($this->pdo->query("SELECT id, name_$l AS name, slug_$l AS slug, slug_fr FROM sections WHERE visible = 1 AND parent_id IS NULL ORDER BY menu_order, id")->fetchAll() as $section) {
            $isOpinion = $section['slug_fr'] === 'opinions';
            if (!$isOpinion && count($blocks) >= self::BLOCKS) {
                continue;
            }
            $items = $this->listings->cards($lang, '', "(s.id = ? OR s.parent_id = ?) AND a.origin = 'natif'$not", [(int) $section['id'], (int) $section['id']], limit: 3);
            if ($items === []) {
                continue;
            }
            if ($isOpinion) {
                $opinions = $items;
            } else {
                $blocks[] = ['name' => $section['name'], 'url' => Urls::section($lang, (string) $section['slug']), 'items' => $items];
            }
        }

        return [$blocks, $opinions];
    }
}
