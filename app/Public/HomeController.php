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

    public function __construct(private Twig $view, private Listings $listings, private FrontPage $front, private Briefs $briefs, private Audience $audience)
    {
    }

    public function index(ServerRequestInterface $request, ResponseInterface $response, string $lang): ResponseInterface
    {
        $page = $this->view->render($response, 'public/home.twig', [
            'lang' => $lang,
            'sections' => $this->listings->menu($lang),
            'front' => $this->front->current($lang),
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
}
