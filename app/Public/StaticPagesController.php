<?php

declare(strict_types=1);

namespace App\Public;

use App\Common\Auth\Users;
use App\Common\Features;
use App\Common\Rbac\Roles;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;

/**
 * Pages fixes du journal, en français et en anglais (T051) : à propos, mentions légales, données
 * personnelles, conditions d'utilisation, contact. Textes provisoires jusqu'à la relecture juridique (T005).
 */
final class StaticPagesController
{
    public const PAGES = ['a-propos', 'mentions-legales', 'confidentialite', 'conditions', 'contact'];

    public function __construct(private Twig $view, private Listings $listings, private Users $users, private Features $features)
    {
    }

    public function show(ServerRequestInterface $request, ResponseInterface $response, string $key, string $lang): ResponseInterface
    {
        $director = $this->users->activeWithRole(Roles::DP)[0]['name'] ?? null;

        return $this->view->render($response, "public/pages/$key.twig", [
            'lang' => $lang,
            'sections' => $this->listings->menu($lang),
            'page_key' => $key,
            'director' => $director,
            'v2' => $this->features->enabled(Features::V2),
            'alternates' => ['fr' => Urls::page('fr', $key), 'en' => Urls::page('en', $key)],
        ]);
    }
}
