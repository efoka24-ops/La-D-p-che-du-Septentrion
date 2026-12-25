<?php

declare(strict_types=1);

namespace App\Public;

use PDO;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;

/** Accueil du site. Le socle n'affiche que le menu des rubriques ; la une arrive avec US1. */
final class HomeController
{
    public function __construct(private Twig $view, private PDO $pdo)
    {
    }

    public function index(ServerRequestInterface $request, ResponseInterface $response, string $lang): ResponseInterface
    {
        $name = $lang === 'en' ? 'name_en' : 'name_fr';
        $slug = $lang === 'en' ? 'slug_en' : 'slug_fr';
        $sections = $this->pdo->query(
            "SELECT $name AS name, $slug AS slug FROM sections WHERE visible = 1 AND parent_id IS NULL ORDER BY menu_order, id"
        )->fetchAll();

        return $this->view->render($response, 'public/home.twig', ['lang' => $lang, 'sections' => $sections]);
    }
}
