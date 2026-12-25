<?php

declare(strict_types=1);

namespace App\Public;

use App\Newsroom\Articles\Status;
use App\Newsroom\Taxonomy\Dossiers;
use PDO;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpNotFoundException;
use Slim\Views\Twig;

/**
 * Pages de rubrique, de sous-rubrique et d'article (T050, US1). Un article vit sous sa rubrique
 * de premier niveau ; /{rubrique}/{x} est une sous-rubrique si elle existe, sinon un article.
 */
final class SectionController
{
    public const PER_PAGE = 20;

    public function __construct(
        private Twig $view,
        private PDO $pdo,
        private Listings $listings,
        private ArticlePage $page,
        private ArticleUrls $urls,
        private Dossiers $dossiers,
        private ?Seo $seo = null,
        private ?\App\Newsroom\Corrections\Corrections $corrections = null,
        private ?\App\Newsroom\Corrections\RightOfReply $replies = null,
        private ?\App\Readers\Subscriptions\Paywall $paywall = null, // US12 : article payant coupé, la suite après contrôle
    ) {
    }

    /** @param array<string, string> $args */
    public function section(ServerRequestInterface $request, ResponseInterface $response, array $args, string $lang): ResponseInterface
    {
        $section = $this->findSection($args['section'], null, $lang) ?? throw new HttpNotFoundException($request);

        return $this->listing($request, $response, $section, null, $lang);
    }

    /** @param array<string, string> $args */
    public function child(ServerRequestInterface $request, ResponseInterface $response, array $args, string $lang): ResponseInterface
    {
        $top = $this->findSection($args['section'], null, $lang) ?? throw new HttpNotFoundException($request);
        $sub = $this->findSection($args['slug'], (int) $top['id'], $lang);
        if ($sub !== null) {
            return $this->listing($request, $response, $top, $sub, $lang);
        }

        return $this->article($request, $response, $top, $args['slug'], $lang);
    }

    /**
     * @param array<string, mixed> $top
     * @param array<string, mixed>|null $sub
     */
    private function listing(ServerRequestInterface $request, ResponseInterface $response, array $top, ?array $sub, string $lang): ResponseInterface
    {
        $page = max(1, (int) ($request->getQueryParams()['page'] ?? 1));
        $current = $sub ?? $top;
        $ids = $sub ? [(int) $sub['id']] : [(int) $top['id'], ...array_map(fn ($c) => (int) $c['id'], $this->children((int) $top['id'], $lang))];
        $items = $this->listings->cards($lang, '', 'a.section_id IN (' . implode(',', $ids) . ')', [], limit: self::PER_PAGE + 1, offset: ($page - 1) * self::PER_PAGE);
        if ($page > 1 && $items === []) {
            throw new HttpNotFoundException($request);
        }
        $base = $this->urls->sectionPath((int) $current['id'], $lang);
        $other = $lang === 'en' ? 'fr' : 'en';

        return $this->view->render($response, 'public/rubrique.twig', [
            'lang' => $lang,
            'sections' => $this->listings->menu($lang),
            'current_section' => $top["slug_$lang"],
            'section' => ['name' => $current["name_$lang"], 'description' => $current["description_$lang"] ?? '', 'url' => $base],
            'parent' => $sub ? ['name' => $top["name_$lang"], 'url' => $this->urls->sectionPath((int) $top['id'], $lang)] : null,
            'children' => array_map(fn ($c) => ['name' => $c["name_$lang"], 'url' => $this->urls->sectionPath((int) $c['id'], $lang), 'current' => $sub && (int) $sub['id'] === (int) $c['id']], $this->children((int) $top['id'], $lang)),
            'items' => array_slice($items, 0, self::PER_PAGE),
            'dossiers' => $page === 1 ? $this->dossiers->forSection((int) $current['id'], $lang) : [],
            'page' => $page,
            'previous_page' => $page > 1 ? $base . ($page > 2 ? '?page=' . ($page - 1) : '') : null,
            'next_page' => count($items) > self::PER_PAGE ? $base . '?page=' . ($page + 1) : null,
            'alternates' => [$lang => $base, $other => $this->urls->sectionPath((int) $current['id'], $other)],
        ]);
    }

    /** @param array<string, mixed> $top */
    private function article(ServerRequestInterface $request, ResponseInterface $response, array $top, string $slug, string $lang): ResponseInterface
    {
        $stmt = $this->pdo->prepare('SELECT a.*, t.id AS translation_id FROM article_translations t JOIN articles a ON a.id = t.article_id WHERE t.lang = ? AND t.slug = ?');
        $stmt->execute([$lang, $slug]);
        $article = $stmt->fetch();
        if (!$article && $lang === 'en') {
            return $this->frenchOnly($request, $response, $slug);
        }
        $article = $article ?: throw new HttpNotFoundException($request);
        $urls = $this->urls->forArticle((int) $article['id']);
        $own = $urls["article:{$article['id']}:$lang"] ?? null;

        if ($article['status'] === Status::DEPUBLIE) {
            return $this->notice($response, $article, $lang, $urls);
        }
        if ($article['status'] !== Status::PUBLIE) {
            throw new HttpNotFoundException($request);
        }
        if ($own !== null && $own !== $request->getUri()->getPath()) {
            return $response->withStatus(301)->withHeader('Location', $own); // rubrique changée
        }
        $translation = $this->pdo->query('SELECT * FROM article_translations WHERE id = ' . (int) $article['translation_id'])->fetch();
        $built = $this->page->build($article, $translation, $lang);
        if ($this->paywall !== null) {
            $built = $this->paywall->cut($built, $translation, $lang);
        }

        return $this->view->render($response, 'public/article.twig', [
            'lang' => $lang,
            'sections' => $this->listings->menu($lang),
            'current_section' => $top["slug_$lang"],
            'page' => $built,
            'seo' => $this->seo?->article($built),
            'corrections' => $this->corrections?->forSubject('article', (int) $article['id'], $lang) ?? [],
            'replies' => $this->replies?->forArticle((int) $article['id']) ?? [],
            'alternates' => $this->alternates($article, $urls),
        ]);
    }

    /**
     * Article dépublié : l'adresse affiche l'avis de la rédaction (T033, US3 scénario 5).
     *
     * @param array<string, mixed> $article
     * @param array<string, string> $urls
     */
    private function notice(ResponseInterface $response, array $article, string $lang, array $urls): ResponseInterface
    {
        $default = $lang === 'en' ? 'This article has been withdrawn by the newsroom.' : 'Cet article a été retiré par la rédaction.';

        return $this->view->render($response->withStatus(410)->withHeader('X-Robots-Tag', 'noindex'), 'public/avis.twig', [
            'lang' => $lang,
            'sections' => $this->listings->menu($lang),
            'notice' => $article["unpublish_notice_$lang"] ?: $default,
            'alternates' => $this->alternates($article, $urls),
        ]);
    }

    /**
     * Page anglaise d'un article repris disponible en français seulement (US18, scénario 5) :
     * avis non indexé, absent du hreflang, avec le lien vers l'article français.
     */
    private function frenchOnly(ServerRequestInterface $request, ResponseInterface $response, string $slug): ResponseInterface
    {
        $stmt = $this->pdo->prepare(
            "SELECT a.id, t.title FROM article_translations t JOIN articles a ON a.id = t.article_id
             JOIN article_translations en ON en.article_id = a.id AND en.lang = 'en'
             WHERE t.lang = 'fr' AND t.slug = ? AND a.origin = 'repris' AND a.status = 'publie' AND en.slug IS NULL"
        );
        $stmt->execute([$slug]);
        $article = $stmt->fetch() ?: throw new HttpNotFoundException($request);
        $id = (int) $article['id'];
        $fr = $this->urls->forArticle($id)["article:$id:fr"] ?? throw new HttpNotFoundException($request);
        $path = $this->frenchOnlyPath($id, $slug);
        if ($path !== $request->getUri()->getPath()) {
            return $response->withStatus(301)->withHeader('Location', $path);
        }

        return $this->view->render($response->withHeader('X-Robots-Tag', 'noindex'), 'public/francais-seulement.twig', [
            'lang' => 'en',
            'sections' => $this->listings->menu('en'),
            'title' => (string) $article['title'],
            'fr_url' => $fr,
            'alternates' => ['fr' => $fr, 'en' => $path, 'hreflang' => ['fr']],
        ]);
    }

    /** Adresse anglaise d'un article repris non traduit : rubrique anglaise, adresse française. */
    private function frenchOnlyPath(int $id, string $frSlug): string
    {
        $top = $this->pdo->query("SELECT COALESCE(p.slug_en, s.slug_en) FROM articles a JOIN sections s ON s.id = a.section_id LEFT JOIN sections p ON p.id = s.parent_id WHERE a.id = $id")->fetchColumn();

        return Urls::article('en', (string) $top, $frSlug);
    }

    /**
     * @param array<string, mixed> $article
     * @param array<string, string> $urls
     * @return array{fr: string, en: string, hreflang?: list<string>}
     */
    private function alternates(array $article, array $urls): array
    {
        $id = (int) $article['id'];
        $fr = $urls["article:$id:fr"] ?? null;
        $en = $urls["article:$id:en"] ?? null;
        if ($en === null && $fr !== null && $article['origin'] === 'repris') {
            // Repris non traduit : la bascule mène à l'avis anglais, seul le français est déclaré
            return ['fr' => $fr, 'en' => $this->frenchOnlyPath($id, basename($fr)), 'hreflang' => ['fr']];
        }

        return ['fr' => $fr ?? '/', 'en' => $en ?? '/en/'];
    }

    /** @return array<string, mixed>|null */
    private function findSection(string $slug, ?int $parent, string $lang): ?array
    {
        $column = $lang === 'en' ? 'slug_en' : 'slug_fr';
        $stmt = $this->pdo->prepare("SELECT * FROM sections WHERE $column = ? AND " . ($parent === null ? 'parent_id IS NULL' : 'parent_id = ' . $parent));
        $stmt->execute([$slug]);

        return $stmt->fetch() ?: null;
    }

    /** @return list<array<string, mixed>> */
    private function children(int $id, string $lang): array
    {
        return $this->pdo->query("SELECT * FROM sections WHERE parent_id = $id AND visible = 1 ORDER BY menu_order, id")->fetchAll();
    }
}
