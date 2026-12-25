<?php

declare(strict_types=1);

namespace App\Public;

use App\Newsroom\Live\LiveRefused;
use App\Newsroom\Live\Lives;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpNotFoundException;
use Slim\Views\Twig;

/**
 * Page publique d'un direct (US14, V3). La page est mise en cache comme les autres ; site.js relit
 * ensuite /direct/{id}.json toutes les 15 s, sans appeler PHP. Données structurées LiveBlogPosting.
 */
final class LiveController
{
    public function __construct(private Twig $view, private Lives $lives, private Listings $listings, private string $appUrl)
    {
        $this->appUrl = rtrim($appUrl, '/');
    }

    /** @param array<string, string> $args */
    public function page(ServerRequestInterface $request, ResponseInterface $response, array $args, string $lang): ResponseInterface
    {
        try {
            $live = $this->lives->view((int) $args['id']);
        } catch (LiveRefused) {
            throw new HttpNotFoundException($request);
        }

        return $this->view->render($response, 'public/direct.twig', [
            'lang' => $lang,
            'sections' => $this->listings->menu($lang),
            'live' => $live,
            'json_url' => '/direct/' . $live['id'] . '.json',
            'alternates' => $live['url'],
            'jsonld' => $this->jsonLd($live, $lang),
        ]);
    }

    /** @param array<string, mixed> $live */
    private function jsonLd(array $live, string $lang): string
    {
        $url = $this->appUrl . $live['url'][$lang];
        $data = array_filter([
            '@context' => 'https://schema.org',
            '@type' => 'LiveBlogPosting',
            'headline' => mb_substr($live['title'][$lang], 0, 110),
            'inLanguage' => $lang,
            'url' => $url,
            'mainEntityOfPage' => $url,
            'coverageStartTime' => $live['opened'],
            'coverageEndTime' => $live['closed'],
            'dateModified' => $live['updated'],
            'publisher' => ['@type' => 'NewsMediaOrganization', 'name' => Seo::PUBLISHER, 'url' => $this->appUrl . '/'],
            'liveBlogUpdate' => array_map(fn (array $e) => [
                '@type' => 'BlogPosting',
                'headline' => mb_substr(strtok($e['text'][$lang], "\n") ?: '', 0, 110),
                'articleBody' => $e['text'][$lang],
                'datePublished' => $e['at'],
                'url' => $url . '#entree-' . $e['id'],
            ], array_slice($live['entries'], 0, 20)),
        ], fn ($v) => $v !== null);

        return json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR);
    }
}
