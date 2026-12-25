<?php

declare(strict_types=1);

namespace App\Newsroom\Http;

use App\Common\Auth\CurrentUser;
use App\Common\Features;
use App\Common\Http\BackOfficeView;
use App\Common\Http\Json;
use App\Common\Http\Session;
use App\Common\Rbac\SectionAccess;
use App\Common\Time;
use App\Newsroom\Articles\ArticleNotes;
use App\Newsroom\Articles\ArticleRefused;
use App\Newsroom\Articles\Articles;
use App\Newsroom\Articles\Status;
use App\Public\ArticlePage;
use PDO;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpNotFoundException;
use Slim\Views\Twig;

/**
 * Éditeur d'article (écran BO-Editeur, US2) : brouillon automatique, verrou d'édition,
 * historique et restauration, commentaires internes, aperçu comme le lecteur.
 */
final class EditorController
{
    public function __construct(
        private BackOfficeView $view,
        private Twig $twig,
        private Articles $articles,
        private ArticleNotes $notes,
        private ArticlePage $page,
        private SectionAccess $access,
        private Features $features,
        private PDO $pdo,
        private Session $session,
        /** @var (\Closure(CurrentUser, array): array<string, mixed>)|null actions du circuit (US3) */
        private ?\Closure $workflowActions = null,
        private ?\App\Newsroom\Articles\ArticleLinks $links = null,
    ) {
    }

    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        [$user, $article] = $this->load($request, $args);
        $editable = $this->articles->canEdit($user, $article);
        $holder = null;
        if ($editable) {
            $holder = $this->articles->lock($user, (int) $article['id']);
        }
        $translations = $this->articles->translations((int) $article['id']);
        foreach ($translations as $lang => $t) {
            $translations[$lang]['blocks_json'] = json_encode(['blocks' => \App\Newsroom\Blocks\Cleaned::decode($t['blocks'])], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE);
            $translations[$lang]['reviewed_local'] = Time::local($t['reviewed_at']);
            $translations[$lang]['complete'] = $this->articles->isComplete($t);
        }
        $sections = $this->pdo->query('SELECT s.id, s.name_fr, p.name_fr AS parent_name FROM sections s LEFT JOIN sections p ON p.id = s.parent_id ORDER BY COALESCE(p.menu_order, s.menu_order), COALESCE(p.id, s.id), s.parent_id IS NOT NULL, s.menu_order')->fetchAll();

        return $this->view->render($request, $response->withHeader('Cache-Control', 'no-store'), 'redaction/editeur.twig', [
            'article' => $article,
            'status_label' => Status::label((string) $article['status']),
            'translations' => $translations,
            'editable' => $editable && $holder === null,
            'refusal' => $this->articles->editRefusal($user, $article),
            'holder' => $holder ? ['name' => $holder['name'], 'since' => Time::local(gmdate('Y-m-d H:i:s', strtotime($holder['until'] . ' UTC') - Articles::LOCK_SECONDS), 'H:i')] : null,
            'can_take_lock' => $editable && $holder !== null,
            'notes' => $this->notes->forArticle((int) $article['id']),
            'can_note' => ArticleNotes::canWrite($user),
            'sections' => array_values(array_filter($sections, fn ($s) => $this->access->allows($user, (int) $s['id']))),
            'limits' => ['title' => Articles::TITLE_ADVISED, 'description' => Articles::DESCRIPTION_ADVISED],
            'show_paid' => $this->features->enabled(Features::V2),
            'show_notify' => $this->features->enabled(Features::V2) && $user->can('editorial.publish'), // US11 : rédacteur en chef seul
            'hero' => $article['hero_media_id'] ? $this->heroSummary((int) $article['hero_media_id']) : null,
            'workflow' => $this->workflowActions ? ($this->workflowActions)($user, $article) : [],
            'links' => $this->links ? $this->links->forEditor((int) $article['id']) : null,
        ]);
    }

    public function save(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        /** @var CurrentUser $user */
        $user = $request->getAttribute('user');
        $body = (array) $request->getParsedBody();
        $lang = (string) ($body['lang'] ?? 'fr');
        $input = array_intersect_key($body, array_flip(['kicker', 'title', 'slug', 'lede', 'description', 'blocks', 'section_id', 'priority', 'sponsored', 'paid', 'comments_open', 'hero_media_id']));
        if ($this->features->enabled(Features::V2) && $user->can('editorial.publish') && array_key_exists('notify', $body)) {
            $input['notify'] = $body['notify']; // US11 : « Envoyer une notification », rédacteur en chef seul
        }
        try {
            $this->readable($request, $user, (int) $args['id']);
            $result = $this->articles->save($user, (int) $args['id'], $lang, $input, ($body['autosave'] ?? '1') !== '0');
            if ($this->links) {
                $result['changed'] = [...$result['changed'], ...$this->links->apply($user, (int) $args['id'], $body)];
            }
        } catch (ArticleRefused $e) {
            return Json::respond($response, ['ok' => false, 'message' => $e->getMessage()], $e->getCode() ?: 400);
        }

        return Json::respond($response, ['ok' => true] + $result);
    }

    public function lock(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        /** @var CurrentUser $user */
        $user = $request->getAttribute('user');
        $body = (array) $request->getParsedBody();
        try {
            $this->readable($request, $user, (int) $args['id']);
            $holder = $this->articles->lock($user, (int) $args['id'], ($body['force'] ?? '') === '1');
        } catch (ArticleRefused $e) {
            return Json::respond($response, ['ok' => false, 'message' => $e->getMessage()], $e->getCode() ?: 400);
        }

        return Json::respond($response, $holder === null ? ['ok' => true] : ['ok' => false, 'holder' => $holder['name']], $holder === null ? 200 : 409);
    }

    public function release(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        /** @var CurrentUser $user */
        $user = $request->getAttribute('user');
        $this->articles->release($user, (int) $args['id']);

        return Json::respond($response, ['ok' => true]);
    }

    public function preview(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        [, $article] = $this->load($request, $args);
        $lang = (string) $args['lang'];
        $translation = $this->articles->translation((int) $article['id'], $lang);

        return $this->previewPage($response, $article, $translation, $lang, 'Aperçu : non publié');
    }

    public function versionPreview(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        [, $article] = $this->load($request, $args);
        $version = $this->articles->versionRow((int) $article['id'], (int) $args['version']) ?? throw new HttpNotFoundException($request);

        return $this->previewPage($response, $article, $version['data'], (string) $version['lang'], 'Aperçu de la version du ' . Time::local($version['created_at']) . ' (' . $version['reason'] . ')');
    }

    public function history(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        [$user, $article] = $this->load($request, $args);
        $versions = $this->articles->versions((int) $article['id']);
        foreach ($versions as $i => $v) {
            $versions[$i]['local'] = Time::local($v['created_at']);
        }
        $translations = $this->articles->translations((int) $article['id']);

        return $this->view->render($request, $response, 'redaction/historique.twig', [
            'article' => $article,
            'title' => $translations['fr']['title'] ?: ($translations['en']['title'] ?: 'Sans titre'),
            'versions' => $versions,
            'can_restore' => $this->articles->canEdit($user, $article),
        ]);
    }

    public function restore(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        [$user, $article] = $this->load($request, $args);
        try {
            $this->articles->restore($user, (int) $article['id'], (int) $args['version']);
            $this->session->flash('Version restaurée. La version remplacée reste dans l’historique.', 'success');
        } catch (ArticleRefused $e) {
            if ($e->getCode() === 403) {
                throw new HttpForbiddenException($request, $e->getMessage());
            }
            $this->session->flash($e->getMessage(), 'error');

            return $response->withStatus(303)->withHeader('Location', "/redaction/articles/{$article['id']}/historique");
        }

        return $response->withStatus(303)->withHeader('Location', "/redaction/articles/{$article['id']}");
    }

    public function addNote(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        [$user, $article] = $this->load($request, $args);
        if (!ArticleNotes::canWrite($user)) {
            throw new HttpForbiddenException($request);
        }
        $body = (array) $request->getParsedBody();
        try {
            $id = $this->notes->add($user, (int) $article['id'], (string) ($body['body'] ?? ''), $body['lang'] ?? null, $body['block_id'] ?? null);
        } catch (ArticleRefused $e) {
            return Json::respond($response, ['ok' => false, 'message' => $e->getMessage()], $e->getCode());
        }

        return Json::respond($response, ['ok' => true, 'id' => $id, 'author' => $user->name]);
    }

    public function resolveNote(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        [$user, $article] = $this->load($request, $args);
        try {
            $this->notes->resolve($user, (int) $article['id'], (int) $args['note']);
        } catch (ArticleRefused $e) {
            return Json::respond($response, ['ok' => false, 'message' => $e->getMessage()], $e->getCode());
        }

        return Json::respond($response, ['ok' => true]);
    }

    /** Recherche d'articles publiés pour le bloc « article lié ». */
    public function search(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $q = trim((string) ($request->getQueryParams()['q'] ?? ''));
        if (mb_strlen($q) < 2) {
            return Json::respond($response, []);
        }
        $stmt = $this->pdo->prepare(
            "SELECT a.id, t.title FROM articles a JOIN article_translations t ON t.article_id = a.id AND t.lang = 'fr'
             WHERE a.status = 'publie' AND t.title LIKE ? ORDER BY a.published_at DESC LIMIT 10"
        );
        $stmt->execute(['%' . $q . '%']);

        return Json::respond($response, $stmt->fetchAll());
    }

    /** @return array<string, mixed>|null */
    private function heroSummary(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT m.alt_fr, v.path FROM media m LEFT JOIN media_variants v ON v.media_id = m.id WHERE m.id = ? ORDER BY v.width LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        return $row ? ['thumb' => '/media/' . $row['path'], 'alt_fr' => $row['alt_fr']] : null;
    }

    /** @return array{0: CurrentUser, 1: array<string, mixed>} */
    private function load(ServerRequestInterface $request, array $args): array
    {
        /** @var CurrentUser $user */
        $user = $request->getAttribute('user');

        return [$user, $this->readable($request, $user, (int) $args['id'])];
    }

    /** @return array<string, mixed> */
    private function readable(ServerRequestInterface $request, CurrentUser $user, int $id): array
    {
        $article = $this->articles->find($id) ?? throw new HttpNotFoundException($request);
        if (!$this->articles->canRead($user, $article)) {
            throw new HttpForbiddenException($request);
        }

        return $article;
    }

    /** @param array<string, mixed> $translation */
    private function previewPage(ResponseInterface $response, array $article, array $translation, string $lang, string $banner): ResponseInterface
    {
        return $this->twig->render($response->withHeader('Cache-Control', 'no-store')->withHeader('X-Robots-Tag', 'noindex, nofollow'), 'public/article.twig', [
            'lang' => $lang,
            'page' => $this->page->build($article, $translation, $lang),
            'preview' => $banner,
            'menu_sections' => [],
            'alternate' => null,
        ]);
    }
}
