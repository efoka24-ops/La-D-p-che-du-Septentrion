<?php

declare(strict_types=1);

namespace App\Public;

use App\Newsroom\Taxonomy\Authors;
use App\Newsroom\Taxonomy\Dossiers;
use PDO;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpNotFoundException;
use Slim\Views\Twig;

/** Pages publiques d'auteur, de mot-clé et de dossier (US4, scénarios 4 à 6). */
final class TaxonomyPages
{
    public function __construct(private Twig $view, private PDO $pdo, private Listings $listings, private Authors $authors, private Dossiers $dossiers)
    {
    }

    /** @param array<string, string> $args */
    public function author(ServerRequestInterface $request, ResponseInterface $response, array $args, string $lang): ResponseInterface
    {
        $author = $this->authors->findBySlug($args['slug'], $lang) ?? throw new HttpNotFoundException($request);

        return $this->page($response, $lang, [
            'kind' => 'author',
            'title' => $author['name'],
            'subtitle' => $author["title_$lang"] ?? '',
            'intro' => $author["bio_$lang"] ?? '',
            'items' => $this->listings->byAuthor((int) $author['id'], $lang),
            'alternates' => ['fr' => Urls::page('fr', 'auteur') . '/' . $author['slug_fr'], 'en' => Urls::page('en', 'auteur') . '/' . $author['slug_en']],
        ]);
    }

    /** @param array<string, string> $args */
    public function tag(ServerRequestInterface $request, ResponseInterface $response, array $args, string $lang): ResponseInterface
    {
        $column = $lang === 'en' ? 'slug_en' : 'slug_fr';
        $stmt = $this->pdo->prepare("SELECT * FROM tags WHERE $column = ?");
        $stmt->execute([$args['slug']]);
        $tag = $stmt->fetch() ?: throw new HttpNotFoundException($request);

        return $this->page($response, $lang, [
            'kind' => 'tag',
            'title' => $tag["name_$lang"],
            'subtitle' => '',
            'intro' => $tag["description_$lang"] ?? '',
            'items' => $this->listings->byTag((int) $tag['id'], $lang),
            'alternates' => ['fr' => Urls::page('fr', 'tag') . '/' . $tag['slug_fr'], 'en' => Urls::page('en', 'tag') . '/' . $tag['slug_en']],
        ]);
    }

    /** @param array<string, string> $args */
    public function dossier(ServerRequestInterface $request, ResponseInterface $response, array $args, string $lang): ResponseInterface
    {
        $dossier = $this->dossiers->findBySlug($args['slug'], $lang) ?? throw new HttpNotFoundException($request);

        return $this->page($response, $lang, [
            'kind' => 'dossier',
            'title' => $dossier["title_$lang"],
            'subtitle' => '',
            'intro' => $dossier["intro_$lang"] ?? '',
            'items' => $this->listings->byDossier((int) $dossier['id'], $lang),
            'alternates' => ['fr' => Urls::page('fr', 'dossier') . '/' . $dossier['slug_fr'], 'en' => Urls::page('en', 'dossier') . '/' . $dossier['slug_en']],
        ]);
    }

    /** @param array<string, mixed> $data */
    private function page(ResponseInterface $response, string $lang, array $data): ResponseInterface
    {
        return $this->view->render($response, 'public/liste.twig', $data + ['lang' => $lang, 'sections' => $this->listings->menu($lang)]);
    }
}
