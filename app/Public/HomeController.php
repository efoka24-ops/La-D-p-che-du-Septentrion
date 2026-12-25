<?php

declare(strict_types=1);

namespace App\Public;

use App\Newsroom\FrontPage;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;

/** Accueil du site : menu des rubriques et une composée par le rédacteur en chef (le reste arrive avec US1). */
final class HomeController
{
    public function __construct(private Twig $view, private Listings $listings, private FrontPage $front)
    {
    }

    public function index(ServerRequestInterface $request, ResponseInterface $response, string $lang): ResponseInterface
    {
        return $this->view->render($response, 'public/home.twig', [
            'lang' => $lang,
            'sections' => $this->listings->menu($lang),
            'front' => $this->front->current($lang),
        ]);
    }
}
