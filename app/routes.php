<?php

declare(strict_types=1);

use App\Ads\Http\MonetisationController;
use App\Common\Audit\AuditLog;
use App\Common\Audit\Http\AuditController;
use App\Common\Auth\Authenticator;
use App\Common\Auth\BackupCodes;
use App\Common\Auth\Http\InstallationController;
use App\Common\Auth\Http\InvitationController;
use App\Common\Auth\Http\LoginController;
use App\Common\Auth\Installation;
use App\Common\Auth\RequireLogin;
use App\Common\Auth\SmsCode;
use App\Common\Auth\Users;
use App\Common\Clock;
use App\Common\Config;
use App\Common\Container;
use App\Common\Database\Migrator;
use App\Common\Http\BackOfficeView;
use App\Common\Http\DeployController;
use App\Common\Http\Session;
use App\Common\Rbac\Http\UsersController;
use App\Common\Rbac\RequirePermission;
use App\Common\Rbac\RoleAssignment;
use App\Newsroom\Http\ArticlesController;
use App\Newsroom\Http\DashboardController;
use App\Newsroom\Http\EditorController;
use App\Public\HomeController;
use Slim\App;
use Slim\Interfaces\RouteCollectorProxyInterface as Group;
use Slim\Views\Twig;

/**
 * Routes : voir specs/001-journal-plateforme/contracts/routes.md.
 * Les contrôleurs sont construits à la demande : une page publique ne charge pas le back-office.
 */
return static function (App $app, Container $c): void {
    /** Appelle $method du contrôleur fabriqué par $make. */
    $to = fn (Closure $make, string $method) => fn ($rq, $rs, array $args = []) => $make()->$method($rq, $rs, $args);

    $home = fn () => new HomeController($c->get(Twig::class), $c->get(\App\Public\Listings::class), $c->get(\App\Newsroom\FrontPage::class), $c->get(\App\Newsroom\Briefs\Briefs::class), $c->get(\App\Public\Metrics\Audience::class), $c->get(PDO::class));
    $sectionPages = fn () => new \App\Public\SectionController($c->get(Twig::class), $c->get(PDO::class), $c->get(\App\Public\Listings::class), $c->get(\App\Public\ArticlePage::class), $c->get(\App\Public\ArticleUrls::class), $c->get(\App\Newsroom\Taxonomy\Dossiers::class), $c->get(\App\Public\Seo::class), $c->get(\App\Newsroom\Corrections\Corrections::class), $c->get(\App\Newsroom\Corrections\RightOfReply::class), $c->get(\App\Readers\Subscriptions\Paywall::class));
    $briefs = fn () => new \App\Newsroom\Http\BriefsController($c->get(BackOfficeView::class), $c->get(\App\Newsroom\Briefs\Briefs::class), $c->get(\App\Common\Features::class), $c->get(Session::class));
    $pages = fn () => new \App\Public\TaxonomyPages($c->get(Twig::class), $c->get(PDO::class), $c->get(\App\Public\Listings::class), $c->get(\App\Newsroom\Taxonomy\Authors::class), $c->get(\App\Newsroom\Taxonomy\Dossiers::class));
    $login = fn () => new LoginController(
        $c->get(BackOfficeView::class), $c->get(Session::class), $c->get(Authenticator::class), $c->get(SmsCode::class),
        $c->get(BackupCodes::class), $c->get(Users::class), $c->get(AuditLog::class), $c->get(Clock::class),
    );
    $invitation = fn () => new InvitationController($c->get(BackOfficeView::class), $c->get(RoleAssignment::class), $c->get(Session::class));
    $installation = fn () => new InstallationController($c->get(BackOfficeView::class), $c->get(Installation::class));
    $dashboard = fn () => new DashboardController($c->get(BackOfficeView::class), $c->get(\App\Newsroom\Articles\Articles::class), $c->get(\App\Newsroom\Briefs\Briefs::class), $c->get(PDO::class), $c->get(\App\Common\Clock::class), $c->get(\App\Import\Reprise::class));
    // US9 : corrections et registre des droits de réponse
    $corrections = fn () => new \App\Newsroom\Http\CorrectionsController($c->get(BackOfficeView::class), $c->get(\App\Newsroom\Corrections\Corrections::class), $c->get(PDO::class), $c->get(Session::class));
    $replies = fn () => new \App\Newsroom\Http\RepliesController($c->get(BackOfficeView::class), $c->get(\App\Newsroom\Corrections\RightOfReply::class), $c->get(Session::class));
    $reprise = fn () => new \App\Import\Http\RepriseController($c->get(BackOfficeView::class), $c->get(\App\Import\Reprise::class), $c->get(PDO::class), $c->get(Session::class));
    $monetisation = fn () => new MonetisationController($c->get(BackOfficeView::class), fn ($user) => $c->get(\App\Readers\Subscriptions\Http\BackOfficeController::class)->board($user)); // US12 : formules, prix, virements
    $ads = fn () => new \App\Ads\Http\CampaignsController($c->get(BackOfficeView::class), $c->get(\App\Ads\Campaigns::class), $c->get(\App\Ads\AdStats::class), $c->get(Session::class));
    $users = fn () => new UsersController($c->get(BackOfficeView::class), $c->get(Users::class), $c->get(RoleAssignment::class), $c->get(Session::class), $c->get(PDO::class));
    $audit = fn () => new AuditController($c->get(BackOfficeView::class), $c->get(AuditLog::class));
    $can = fn (string $permission) => new RequirePermission($permission);
    $articles = fn () => new ArticlesController($c->get(BackOfficeView::class), $c->get(\App\Newsroom\Articles\Articles::class), $c->get(\App\Common\Rbac\SectionAccess::class), $c->get(PDO::class));
    $editor = fn () => new EditorController(
        $c->get(BackOfficeView::class), $c->get(Twig::class), $c->get(\App\Newsroom\Articles\Articles::class), $c->get(\App\Newsroom\Articles\ArticleNotes::class),
        $c->get(\App\Public\ArticlePage::class), $c->get(\App\Common\Rbac\SectionAccess::class), $c->get(\App\Common\Features::class), $c->get(PDO::class), $c->get(Session::class),
        fn ($user, array $article) => $c->get(\App\Newsroom\Workflow::class)->actionsFor($user, $article),
        $c->get(\App\Newsroom\Articles\ArticleLinks::class),
    );
    $workflow = fn () => new \App\Newsroom\Http\WorkflowController($c->get(BackOfficeView::class), $c->get(\App\Newsroom\Workflow::class), $c->get(\App\Newsroom\Articles\Articles::class), $c->get(Session::class));
    $media = fn () => new \App\Newsroom\Http\MediaController($c->get(BackOfficeView::class), $c->get(\App\Newsroom\Media\MediaLibrary::class), $c->get(Session::class));
    $curation = fn () => new \App\Newsroom\Http\CurationController(
        $c->get(BackOfficeView::class), $c->get(\App\Newsroom\FrontPage::class), $c->get(\App\Newsroom\Taxonomy\Dossiers::class), $c->get(\App\Newsroom\Taxonomy\Authors::class),
        $c->get(\App\Newsroom\Sections\Sections::class), $c->get(\App\Public\Listings::class), $c->get(PDO::class), $c->get(Session::class),
    );
    $sections = fn () => new \App\Newsroom\Http\SectionsController($c->get(BackOfficeView::class), $c->get(\App\Newsroom\Sections\Sections::class), $c->get(\App\Newsroom\Taxonomy\Tags::class), $c->get(PDO::class), $c->get(Session::class));

    // Site public, français à la racine, anglais sous /en/ ; pages mises en cache pour Apache (T053)
    $cache = fn ($rq, $handler) => $c->get(\App\Common\Cache\CacheMiddleware::class)->process($rq, $handler);
    $app->redirect('/en', '/en/', 301);
    $searchPage = fn () => new \App\Public\SearchController($c->get(Twig::class), $c->get(\App\Public\Search::class), $c->get(\App\Public\Listings::class));
    $app->group('', function (Group $site) use ($home, $pages, $searchPage) {
        $site->get('/', fn ($rq, $rs) => $home()->index($rq, $rs, 'fr'));
        $site->get('/en/', fn ($rq, $rs) => $home()->index($rq, $rs, 'en'));
        foreach (['fr', 'en'] as $lang) {
            $site->get(\App\Public\Urls::page($lang, 'fil-info'), fn ($rq, $rs) => $home()->wire($rq, $rs, $lang));
            $site->get(\App\Public\Urls::page($lang, 'recherche'), fn ($rq, $rs) => $searchPage()->index($rq, $rs, $lang));
            $site->get(\App\Public\Urls::page($lang, 'auteur') . '/{slug}', fn ($rq, $rs, $a) => $pages()->author($rq, $rs, $a, $lang));
            $site->get(\App\Public\Urls::page($lang, 'tag') . '/{slug}', fn ($rq, $rs, $a) => $pages()->tag($rq, $rs, $a, $lang));
            $site->get(\App\Public\Urls::page($lang, 'dossier') . '/{slug}', fn ($rq, $rs, $a) => $pages()->dossier($rq, $rs, $a, $lang));
        }
    })->add($cache);

    // Pages fixes (T051) : hors cache, les mentions légales nomment le directeur de la publication en place
    $staticPages = fn () => new \App\Public\StaticPagesController($c->get(Twig::class), $c->get(\App\Public\Listings::class), $c->get(\App\Common\Auth\Users::class), $c->get(\App\Common\Features::class));
    foreach (\App\Public\StaticPagesController::PAGES as $key) {
        foreach (['fr', 'en'] as $lang) {
            $app->get(\App\Public\Urls::page($lang, $key), fn ($rq, $rs) => $staticPages()->show($rq, $rs, $key, $lang));
        }
    }

    // Espace lecteur (phase 15, FR-022) : seulement à partir de la V2 ; avant, ces adresses répondent 404.
    // Déclaré avant les rubriques et articles (FastRoute) ; pages personnelles en no-store, hors cache.
    if ($c->get(\App\Common\Features::class)->enabled(\App\Common\Features::V2)) {
        $account = fn () => $c->get(\App\Readers\Accounts\Http\AccountController::class);
        foreach (['fr', 'en'] as $lang) {
            $u = \App\Readers\Accounts\ReaderUrls::all($lang);
            $app->get($u['home'], fn ($rq, $rs) => $account()->home($rq, $rs, $lang));
            $app->get($u['signup'], fn ($rq, $rs) => $account()->signupForm($rq, $rs, $lang));
            $app->post($u['signup'], fn ($rq, $rs) => $account()->signup($rq, $rs, $lang));
            $app->get($u['login'], fn ($rq, $rs) => $account()->loginForm($rq, $rs, $lang));
            $app->post($u['login'], fn ($rq, $rs) => $account()->login($rq, $rs, $lang));
            $app->post($u['logout'], fn ($rq, $rs) => $account()->logout($rq, $rs, $lang));
            $app->get($u['verify'], fn ($rq, $rs) => $account()->verifyForm($rq, $rs, $lang));
            $app->post($u['verify'], fn ($rq, $rs) => $account()->verify($rq, $rs, $lang));
            $app->post($u['resend'], fn ($rq, $rs) => $account()->resend($rq, $rs, $lang));
            $app->get($u['email'] . '/{token:[a-f0-9]{64}}', fn ($rq, $rs, $a) => $account()->confirmEmail($rq, $rs, $a, $lang));
            $app->get($u['forgot'], fn ($rq, $rs) => $account()->forgotForm($rq, $rs, $lang));
            $app->post($u['forgot'], fn ($rq, $rs) => $account()->forgot($rq, $rs, $lang));
            $app->get($u['forgot'] . '/{token:[a-f0-9]{64}}', fn ($rq, $rs, $a) => $account()->resetForm($rq, $rs, $a, $lang));
            $app->post($u['forgot'] . '/{token:[a-f0-9]{64}}', fn ($rq, $rs, $a) => $account()->reset($rq, $rs, $a, $lang));
            $app->post($u['profile'], fn ($rq, $rs) => $account()->profile($rq, $rs, $lang));
            $app->post($u['delete'], fn ($rq, $rs) => $account()->delete($rq, $rs, $lang));
        }

        // Commentaires (US10) : fragment chargé après le texte (no-store), la page article reste en cache
        $comments = fn () => $c->get(\App\Readers\Comments\Http\CommentsController::class);
        foreach (['fr' => ['/commentaires', '/signalement/'], 'en' => ['/en/comments', '/report/']] as $lang => [$base, $report]) {
            $app->get($base . '/{id:[0-9]+}', fn ($rq, $rs, $a) => $comments()->fragment($rq, $rs, $a, $lang));
            $app->post($base . '/{id:[0-9]+}', fn ($rq, $rs, $a) => $comments()->store($rq, $rs, $a, $lang));
            $app->post($base . $report . '{id:[0-9]+}', fn ($rq, $rs, $a) => $comments()->report($rq, $rs, $a, $lang));
        }

        // File de modération (US10) : modérateur, secrétariat, rédacteur en chef ; le DP consulte
        $moderation = fn () => $c->get(\App\Readers\Comments\Http\ModerationController::class);
        $app->group('/redaction/commentaires', function (Group $bo) use ($to, $can, $moderation) {
            $bo->get('', $to($moderation, 'index'))->add($can('comments.read'));
            $bo->post('/reglage', $to($moderation, 'settings'))->add($can('editorial.publish'));
            $bo->post('/article/{id:[0-9]+}', $to($moderation, 'article'))->add($can('editorial.publish'));
            $bo->post('/{id:[0-9]+}/{action:publier|refuser}', $to($moderation, 'act'))->add($can('comments.moderate'));
        })->add(fn ($rq, $handler) => $c->get(RequireLogin::class)->process($rq, $handler));
    }

    // Formulaire public de droit de réponse (US9, V2) : avant les rubriques et articles (FastRoute), jamais en cache
    if ($c->get(\App\Common\Features::class)->enabled(\App\Common\Features::V2)) {
        $replyForm = fn () => new \App\Public\RightOfReplyController($c->get(Twig::class), $c->get(\App\Newsroom\Corrections\RightOfReply::class), $c->get(\App\Public\Listings::class));
        foreach (\App\Public\RightOfReplyController::PATHS as $lang => $path) {
            $app->get($path, fn ($rq, $rs) => $replyForm()->form($rq, $rs, $lang));
            $app->post($path, fn ($rq, $rs) => $replyForm()->submit($rq, $rs, $lang));
        }
    }

    // Alertes (US11) : toujours déclarées (sinon une rubrique répondrait 405) ; 404 avant la V2 ou sans clés VAPID
    $alerts = fn () => new \App\Readers\Alerts\Http\AlertsController($c->get(\App\Readers\Alerts\Alerts::class));
    $app->post(\App\Readers\Newsletters\NewsletterUrls::ALERTS_SUBSCRIBE, fn ($rq, $rs) => $alerts()->subscribe($rq, $rs));
    $app->post(\App\Readers\Newsletters\NewsletterUrls::ALERTS_UNSUBSCRIBE, fn ($rq, $rs) => $alerts()->unsubscribe($rq, $rs));

    // Lettres (US11) : à partir de la V2 ; liens des e-mails signés, pages en no-store
    if ($c->get(\App\Common\Features::class)->enabled(\App\Common\Features::V2)) {
        $letters = fn () => new \App\Readers\Newsletters\Http\NewslettersController($c->get(Twig::class), $c->get(\App\Readers\Newsletters\Newsletters::class), $c->get(\App\Public\Listings::class), $c->get(Session::class));
        foreach (['fr', 'en'] as $lang) {
            $home = \App\Readers\Newsletters\NewsletterUrls::to($lang, 'home');
            $confirm = \App\Readers\Newsletters\NewsletterUrls::to($lang, 'confirm') . '/{token:[a-f0-9]{64}}';
            $unsubscribe = \App\Readers\Newsletters\NewsletterUrls::to($lang, 'unsubscribe') . '/{token:[0-9]+\.[a-f0-9]{64}}/{list:[a-z0-9-]+}';
            $app->get($home, fn ($rq, $rs) => $letters()->form($rq, $rs, $lang));
            $app->post($home, fn ($rq, $rs) => $letters()->subscribe($rq, $rs, $lang));
            $app->get($confirm, fn ($rq, $rs, $a) => $letters()->confirmPage($rq, $rs, $a, $lang));
            $app->post($confirm, fn ($rq, $rs, $a) => $letters()->confirm($rq, $rs, $a, $lang));
            $app->get($unsubscribe, fn ($rq, $rs, $a) => $letters()->unsubscribePage($rq, $rs, $a, $lang));
            $app->post($unsubscribe, fn ($rq, $rs, $a) => $letters()->unsubscribe($rq, $rs, $a, $lang));
        }
        $editions = fn () => new \App\Readers\Newsletters\Http\EditionsController($c->get(BackOfficeView::class), $c->get(\App\Readers\Newsletters\Editions::class), $c->get(\App\Readers\Newsletters\Newsletters::class), $c->get(Session::class), $c->get(Clock::class));
        $app->group('/redaction/lettres', function (Group $bo) use ($to, $can, $editions) {
            $bo->get('', $to($editions, 'index'))->add($can('newsletters.compose'));
            $bo->post('', $to($editions, 'store'))->add($can('newsletters.compose'));
            $bo->get('/{id:[0-9]+}', $to($editions, 'show'))->add($can('newsletters.compose'));
            $bo->post('/{id:[0-9]+}', $to($editions, 'update'))->add($can('newsletters.compose'));
        })->add(fn ($rq, $handler) => $c->get(RequireLogin::class)->process($rq, $handler));
    }

    // Audience (US15, V3) : rédaction seule ; 404 tant que la V3 n'est pas livrée
    $audience = fn () => $c->get(\App\Public\Metrics\Http\AudienceController::class);
    $app->group('/redaction/audience', function (Group $bo) use ($to, $can, $audience) {
        $bo->get('', $to($audience, 'index'))->add($can('audience.read'));
        $bo->get('/export.csv', $to($audience, 'export'))->add($can('audience.read'));
    })->add(fn ($rq, $handler) => $c->get(RequireLogin::class)->process($rq, $handler));

    // Direct (US14, V3) : page publique en cache, mise à jour par /direct/{id}.json ; avant les rubriques (FastRoute)
    if ($c->get(\App\Common\Features::class)->enabled(\App\Common\Features::V3)) {
        $livePage = fn () => new \App\Public\LiveController($c->get(Twig::class), $c->get(\App\Newsroom\Live\Lives::class), $c->get(\App\Public\Listings::class), (string) $c->get(Config::class)->get('APP_URL'));
        $app->group('', function (Group $site) use ($livePage) {
            $site->get('/direct/{id:[0-9]+}', fn ($rq, $rs, $a) => $livePage()->page($rq, $rs, $a, 'fr'));
            $site->get('/en/live/{id:[0-9]+}', fn ($rq, $rs, $a) => $livePage()->page($rq, $rs, $a, 'en'));
        })->add($cache);
        $live = fn () => new \App\Newsroom\Live\Http\LiveController($c->get(BackOfficeView::class), $c->get(\App\Newsroom\Live\Lives::class), $c->get(Session::class));
        $app->group('/redaction/direct', function (Group $bo) use ($to, $can, $live) {
            $bo->get('', $to($live, 'index'))->add($can('live.write'));
            $bo->post('', $to($live, 'store'))->add($can('live.manage'));
            $bo->get('/{id:[0-9]+}', $to($live, 'show'))->add($can('live.write'));
            $bo->post('/{id:[0-9]+}/entrees', $to($live, 'entry'))->add($can('live.write'));
            $bo->post('/{id:[0-9]+}/entrees/{entry:[0-9]+}', $to($live, 'correct'))->add($can('live.write'));
            $bo->post('/{id:[0-9]+}/entrees/{entry:[0-9]+}/epingle', $to($live, 'pin'))->add($can('live.write'));
            $bo->post('/{id:[0-9]+}/bandeau', $to($live, 'banner'))->add($can('editorial.publish'));
            $bo->post('/{id:[0-9]+}/clore', $to($live, 'close'))->add($can('live.manage'));
        })->add(fn ($rq, $handler) => $c->get(RequireLogin::class)->process($rq, $handler));
    }

    // Abonnement (US12) : pages lecteur (V2), notification de la passerelle, back-office des prix et virements
    (require __DIR__ . '/routes_abonnement.php')($app, $c, $to, $can);

    // Plans de site, flux RSS et robots.txt (US8)
    $feeds = fn () => $c->get(\App\Public\FeedsController::class);
    $app->get('/robots.txt', fn ($rq, $rs) => $feeds()->robots($rq, $rs));
    $app->get('/sitemap.xml', fn ($rq, $rs) => $feeds()->sitemap($rq, $rs));
    foreach (['fr', 'en'] as $lang) {
        $p = \App\Public\Urls::prefix($lang);
        $app->get($p . '/sitemap-news.xml', fn ($rq, $rs) => $feeds()->newsSitemap($rq, $rs, $lang));
        $app->get($p . '/rss.xml', fn ($rq, $rs) => $feeds()->rss($rq, $rs, $lang));
    }

    // Supervision : répond sans toucher à la base
    $app->get('/sante', function ($rq, $rs) {
        $rs->getBody()->write('ok');

        return $rs->withHeader('Content-Type', 'text/plain');
    });

    // Déploiement et installation sans SSH
    $deploy = fn () => new DeployController($c->get(Config::class), $c->get(Migrator::class), [\App\Kernel::ROOT . '/storage/cache/twig', (string) $c->get(Config::class)->get('PAGE_CACHE_DIR')], fn () => $c->get(\App\Common\Backup\Backup::class), fn () => $c->get(\App\Ads\Campaigns::class)->publishActive());
    $app->post('/_deploy/backup', fn ($rq, $rs) => $deploy()->backup($rq, $rs));
    $app->post('/_deploy/migrate', fn ($rq, $rs) => $deploy()->migrate($rq, $rs));
    $app->post('/_deploy/demo', fn ($rq, $rs) => $deploy()->demo($rq, $rs, fn () => new \App\Common\Demo\DemoContent(
        $c->get(PDO::class), $c->get(\App\Common\Auth\Users::class), $c->get(\App\Newsroom\Sections\Sections::class), $c->get(\App\Newsroom\Media\MediaLibrary::class),
        $c->get(\App\Newsroom\Articles\Articles::class), $c->get(\App\Newsroom\Workflow::class), $c->get(\App\Newsroom\FrontPage::class), $c->get(\App\Newsroom\Briefs\Briefs::class),
        \App\Kernel::ROOT . '/storage/cache',
    )));
    $app->get('/installation/{jeton}', $to($installation, 'show'));
    $app->post('/installation/{jeton}', $to($installation, 'install'));

    // Back-office : pages ouvertes sans compte
    $app->get('/redaction/connexion', $to($login, 'form'));
    $app->post('/redaction/connexion', $to($login, 'login'));
    $app->get('/redaction/connexion/code', $to($login, 'codeForm'));
    $app->post('/redaction/connexion/code', $to($login, 'code'));
    $app->post('/redaction/deconnexion', $to($login, 'logout'));
    $app->get('/redaction/invitation/{jeton}', $to($invitation, 'show'));
    $app->post('/redaction/invitation/{jeton}', $to($invitation, 'accept'));

    // Back-office : compte connecté, droits vérifiés route par route
    $app->group('/redaction', function (Group $bo) use ($to, $can, $login, $dashboard, $monetisation, $ads, $users, $audit, $articles, $editor, $workflow, $media, $sections, $curation, $briefs, $reprise, $corrections, $replies) {
        $bo->get('', $to($login, 'home'));
        $bo->get('/tableau-de-bord', $to($dashboard, 'index'))->add($can('editorial.read'));
        $bo->get('/monetisation', $to($monetisation, 'index'))->add($can('monetisation.read'));

        // Publicité (US13)
        $bo->get('/publicite', $to($ads, 'index'))->add($can('monetisation.read'));
        $bo->get('/publicite/nouvelle', $to($ads, 'create'))->add($can('monetisation.manage'));
        $bo->post('/publicite', $to($ads, 'store'))->add($can('monetisation.manage'));
        $bo->get('/publicite/{id:[0-9]+}', $to($ads, 'show'))->add($can('monetisation.read'));
        $bo->post('/publicite/{id:[0-9]+}', $to($ads, 'update'))->add($can('monetisation.manage'));
        $bo->post('/publicite/{id:[0-9]+}/statut', $to($ads, 'status'))->add($can('monetisation.manage'));

        // Articles (US2, US3)
        $bo->get('/articles', $to($articles, 'index'))->add($can('editorial.read'));
        $bo->get('/articles/nouveau', $to($articles, 'create'))->add($can('editorial.write'));
        $bo->post('/articles', $to($articles, 'store'))->add($can('editorial.write'));
        $bo->get('/articles/recherche', $to($editor, 'search'))->add($can('editorial.read'));
        $bo->get('/articles/{id:[0-9]+}', $to($editor, 'show'))->add($can('editorial.read'));
        $bo->post('/articles/{id:[0-9]+}/enregistrer', $to($editor, 'save'))->add($can('editorial.write'));
        $bo->post('/articles/{id:[0-9]+}/verrou', $to($editor, 'lock'))->add($can('editorial.write'));
        $bo->post('/articles/{id:[0-9]+}/liberer', $to($editor, 'release'))->add($can('editorial.read'));
        $bo->get('/articles/{id:[0-9]+}/apercu/{lang:fr|en}', $to($editor, 'preview'))->add($can('editorial.read'));
        $bo->get('/articles/{id:[0-9]+}/historique', $to($editor, 'history'))->add($can('editorial.read'));
        $bo->get('/articles/{id:[0-9]+}/versions/{version:[0-9]+}', $to($editor, 'versionPreview'))->add($can('editorial.read'));
        $bo->post('/articles/{id:[0-9]+}/versions/{version:[0-9]+}/restaurer', $to($editor, 'restore'))->add($can('editorial.write'));
        $bo->post('/articles/{id:[0-9]+}/notes', $to($editor, 'addNote'))->add($can('editorial.read'));
        $bo->post('/articles/{id:[0-9]+}/notes/{note:[0-9]+}/resoudre', $to($editor, 'resolveNote'))->add($can('editorial.read'));
        $bo->post('/articles/{id:[0-9]+}/circuit/{action:[a-z-]+}', $to($workflow, 'act'))->add($can('editorial.read'));
        $bo->post('/articles/lot', $to($workflow, 'bulk'))->add($can('editorial.write'));
        $bo->get('/mobile', $to($workflow, 'mobile'))->add($can('editorial.review'));

        // Médiathèque (US5)
        $bo->get('/medias', $to($media, 'index'))->add($can('editorial.write'));
        $bo->post('/medias', $to($media, 'upload'))->add($can('media.manage'));
        $bo->post('/medias/liens', $to($media, 'link'))->add($can('media.manage'));
        $bo->get('/medias/choisir', $to($media, 'picker'))->add($can('editorial.write'));
        $bo->get('/medias/{id:[0-9]+}.json', $to($media, 'json'))->add($can('editorial.write'));
        $bo->get('/medias/{id:[0-9]+}', $to($media, 'show'))->add($can('editorial.write'));
        $bo->post('/medias/{id:[0-9]+}', $to($media, 'update'))->add($can('media.manage'));
        $bo->post('/medias/{id:[0-9]+}/recadrer', $to($media, 'crop'))->add($can('media.manage'));
        $bo->post('/medias/{id:[0-9]+}/supprimer', $to($media, 'delete'))->add($can('media.manage'));

        // Rubriques et mots-clés (US4)
        $bo->get('/rubriques', $to($sections, 'index'))->add($can('sections.manage'));
        $bo->post('/rubriques', $to($sections, 'store'))->add($can('sections.manage'));
        $bo->post('/rubriques/ordre', $to($sections, 'reorder'))->add($can('sections.manage'));
        $bo->post('/rubriques/{id:[0-9]+}', $to($sections, 'update'))->add($can('sections.manage'));
        $bo->post('/mots-cles/fusion', $to($sections, 'mergeTags'))->add($can('sections.manage'));
        $bo->post('/mots-cles/{id:[0-9]+}', $to($sections, 'renameTag'))->add($can('sections.manage'));

        // Fil info (US16)
        $bo->get('/fil-info', $to($briefs, 'index'))->add($can('editorial.write'));
        $bo->post('/fil-info', $to($briefs, 'store'))->add($can('editorial.write'));
        $bo->post('/fil-info/{id:[0-9]+}', $to($briefs, 'update'))->add($can('editorial.write'));
        $bo->post('/fil-info/{id:[0-9]+}/{action:proposer|publier|retirer|supprimer}', $to($briefs, 'act'))->add($can('editorial.write'));

        // Corrections et droits de réponse (US9)
        $bo->get('/articles/{id:[0-9]+}/corrections', $to($corrections, 'article'))->add($can('editorial.read'));
        $bo->post('/articles/{id:[0-9]+}/corrections', $to($corrections, 'addToArticle'))->add($can('editorial.review'));
        $bo->post('/fil-info/{id:[0-9]+}/correction', $to($corrections, 'addToBrief'))->add($can('editorial.review'));
        $bo->get('/droits-de-reponse', $to($replies, 'index'))->add($can('replies.manage'));
        $bo->post('/droits-de-reponse', $to($replies, 'store'))->add($can('replies.manage'));
        $bo->get('/droits-de-reponse/{id:[0-9]+}', $to($replies, 'show'))->add($can('replies.manage'));
        $bo->post('/droits-de-reponse/{id:[0-9]+}/{action:examiner|publier|refuser|rattacher}', $to($replies, 'act'))->add($can('replies.manage'));

        // Reprise des contenus (US18) : suivi (DP, RC), vérification (SR, RC), lancement et mise en ligne (RC)
        $bo->get('/reprise', $to($reprise, 'index'))->add($can('editorial.read'));
        $bo->get('/reprise/lots/{id:[0-9]+}', $to($reprise, 'show'))->add($can('editorial.read'));
        $bo->post('/reprise/lots', $to($reprise, 'launch'))->add($can('reprise.manage'));
        $bo->post('/reprise/lots/{id:[0-9]+}/credit', $to($reprise, 'credit'))->add($can('reprise.manage'));
        $bo->post('/reprise/lots/{id:[0-9]+}/mettre-en-ligne', $to($reprise, 'publish'))->add($can('reprise.manage'));
        $bo->post('/reprise/articles/{id:[0-9]+}/verifier', $to($reprise, 'verify'))->add($can('reprise.verify'));
        $bo->post('/reprise/articles/{id:[0-9]+}/renvoyer', $to($reprise, 'sendBack'))->add($can('reprise.verify'));

        // Une, dossiers, auteurs (US4)
        $bo->get('/une', $to($curation, 'front'))->add($can('editorial.frontpage'));
        $bo->post('/une', $to($curation, 'composeFront'))->add($can('editorial.frontpage'));
        $bo->get('/dossiers', $to($curation, 'dossiers'))->add($can('editorial.review'));
        $bo->post('/dossiers', $to($curation, 'createDossier'))->add($can('editorial.review'));
        $bo->get('/dossiers/{id:[0-9]+}', $to($curation, 'dossier'))->add($can('editorial.review'));
        $bo->post('/dossiers/{id:[0-9]+}', $to($curation, 'updateDossier'))->add($can('editorial.review'));
        $bo->get('/auteurs', $to($curation, 'authorsIndex'))->add($can('editorial.review'));
        $bo->post('/auteurs', $to($curation, 'createAuthor'))->add($can('editorial.review'));
        $bo->post('/auteurs/{id:[0-9]+}', $to($curation, 'updateAuthor'))->add($can('editorial.review'));

        $bo->get('/utilisateurs', $to($users, 'index'))->add($can('users.manage'));
        $bo->post('/utilisateurs/invitations', $to($users, 'invite'))->add($can('users.manage'));
        $bo->post('/utilisateurs/{id:[0-9]+}/roles', $to($users, 'setRoles'))->add($can('users.manage'));
        $bo->post('/utilisateurs/{id:[0-9]+}/suspendre', $to($users, 'suspend'))->add($can('users.manage'));
        $bo->post('/utilisateurs/{id:[0-9]+}/reactiver', $to($users, 'reactivate'))->add($can('users.manage'));

        $bo->get('/audit', $to($audit, 'index'))->add($can('audit.read'));
    })->add(fn ($rq, $handler) => $c->get(RequireLogin::class)->process($rq, $handler));

    // Rubriques et articles en dernier : toute adresse fixe d'un ou deux segments doit être déclarée avant (FastRoute)
    $app->group('', function (Group $site) use ($sectionPages) {
        $slug = '{section:[a-z0-9-]+}';
        $site->get('/en/' . $slug, fn ($rq, $rs, $a) => $sectionPages()->section($rq, $rs, $a, 'en'));
        $site->get('/en/' . $slug . '/{slug:[a-z0-9-]+}', fn ($rq, $rs, $a) => $sectionPages()->child($rq, $rs, $a, 'en'));
        $site->get('/' . $slug, fn ($rq, $rs, $a) => $sectionPages()->section($rq, $rs, $a, 'fr'));
        $site->get('/' . $slug . '/{slug:[a-z0-9-]+}', fn ($rq, $rs, $a) => $sectionPages()->child($rq, $rs, $a, 'fr'));
    })->add($cache);
};
