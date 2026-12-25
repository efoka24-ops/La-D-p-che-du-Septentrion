<?php

declare(strict_types=1);

use App\Common\Audit\AuditLog;
use App\Common\Auth\Authenticator;
use App\Common\Auth\BackupCodes;
use App\Common\Auth\Installation;
use App\Common\Auth\Passwords;
use App\Common\Auth\RequireLogin;
use App\Common\Auth\SmsCode;
use App\Common\Auth\Users;
use App\Common\Clock;
use App\Common\Config;
use App\Common\Container;
use App\Common\Http\BackOfficeView;
use App\Common\Http\Session;
use App\Common\Mail\LogMailer;
use App\Common\Mail\Mailer;
use App\Common\Rbac\RoleAssignment;
use App\Common\Rbac\SectionAccess;
use App\Integrations\Teeeotp\OtpProvider;
use App\Integrations\Teeeotp\TeeeOtpClient;
use App\Kernel;
use App\Newsroom\Articles\ArticleNotes;
use App\Newsroom\Articles\Articles;
use App\Newsroom\Blocks\BlockCleaner;
use App\Newsroom\Blocks\BlockRenderer;
use App\Newsroom\Blocks\HtmlCleaner;
use App\Newsroom\Workflow;
use App\Newsroom\Media\ImageProcessor;
use App\Newsroom\Media\MediaLibrary;
use App\Common\Jobs\Scheduler;
use App\Newsroom\Sections\Sections;
use App\Newsroom\Taxonomy\Tags;
use App\Public\ArticlePage;
use App\Public\ArticleUrls;
use App\Public\Redirects;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Views\Twig;

/**
 * Services des modules métier, ajoutés au fil des phases.
 * Chaque module déclare ici ses fabriques ; les tests peuvent les remplacer.
 */
return static function (Container $c, Config $config): void {
    // Intégrations
    $c->factory(OtpProvider::class, fn () => new TeeeOtpClient($config->get('TEEEOTP_URL', 'https://trugroup.cm/teeeotp'), $config->get('TEEEOTP_API_KEY')));
    // E-mails : envoi SMTP quand MAIL_HOST est renseigné, sinon écrits dans storage/logs/mail.log
    $c->factory(Mailer::class, fn () => $config->get('MAIL_HOST')
        ? new \App\Common\Mail\SmtpMailer(
            (string) $config->get('MAIL_HOST'),
            (int) $config->get('MAIL_PORT', '465'),
            (string) $config->get('MAIL_ENCRYPTION', 'ssl'),
            (string) $config->get('MAIL_USERNAME', ''),
            (string) $config->get('MAIL_PASSWORD', ''),
            (string) $config->get('MAIL_FROM', 'noreply@localhost'),
            (string) $config->get('MAIL_FROM_NAME', 'La Dépêche du Septentrion'),
            Kernel::ROOT . '/storage/logs/mail-errors.log',
        )
        : new LogMailer(Kernel::ROOT . '/storage/logs/mail.log', $config->get('MAIL_FROM', 'redaction@localhost')));

    // Comptes, code SMS, audit (US6)
    $c->factory(Passwords::class, fn () => new Passwords());
    $c->factory(Users::class, fn (Container $c) => new Users($c->get(PDO::class), $c->get(Clock::class)));
    $c->factory(AuditLog::class, fn (Container $c) => new AuditLog($c->get(PDO::class), $c->get(Clock::class)));
    $c->factory(BackupCodes::class, fn (Container $c) => new BackupCodes($c->get(PDO::class), $c->get(Clock::class), $config->get('APP_KEY')));
    $c->factory(SmsCode::class, fn (Container $c) => new SmsCode($c->get(PDO::class), $c->get(Clock::class), $c->get(OtpProvider::class)));
    $c->factory(Authenticator::class, fn (Container $c) => new Authenticator($c->get(Users::class), $c->get(Passwords::class), $c->get(AuditLog::class), $c->get(Clock::class)));
    $c->factory(RequireLogin::class, fn (Container $c) => new RequireLogin($c->get(Session::class), $c->get(Users::class), $c->get(Clock::class), new ResponseFactory()));
    $c->factory(SectionAccess::class, fn () => new SectionAccess());
    $c->factory(RoleAssignment::class, fn (Container $c) => new RoleAssignment(
            $c->get(PDO::class),
        $c->get(Users::class),
            $c->get(AuditLog::class),
        $c->get(Mailer::class),
            $c->get(Clock::class),
        $c->get(Passwords::class),
        $c->get(BackupCodes::class),
        $config->get('APP_URL'),
    ));
    $c->factory(Installation::class, fn (Container $c) => new Installation(
        $config,
            $c->get(PDO::class),
            $c->get(Clock::class),
        $c->get(Users::class),
        $c->get(Passwords::class),
        $c->get(RoleAssignment::class),
        fn () => $c->get(Sections::class)->seed(),
    ));
    $c->factory(BackOfficeView::class, fn (Container $c) => new BackOfficeView($c->get(Twig::class), $c->get(\App\Common\Features::class)));

    // Rédaction : contenu, articles, notes internes (US2)
    $c->factory(HtmlCleaner::class, fn () => new HtmlCleaner());
    $c->factory(BlockCleaner::class, fn (Container $c) => new BlockCleaner($c->get(HtmlCleaner::class)));
    $c->factory(BlockRenderer::class, fn () => new BlockRenderer());
    $c->factory(Articles::class, function (Container $c) {
        $articles = new Articles(
            $c->get(PDO::class),
            $c->get(Clock::class),
            $c->get(SectionAccess::class),
            $c->get(BlockCleaner::class),
            $c->get(BlockRenderer::class),
            $c->get(HtmlCleaner::class),
            $c->get(AuditLog::class),
        );
        // Médias utilisés (image principale, blocs image) : suppression refusée, usage unique suivi
        $articles->onChange(function (array $article, $user, array $fields) use ($c) {
            if (array_filter($fields, fn ($f) => str_ends_with($f, '.blocks') || $f === 'hero_media_id')) {
                $c->get(MediaLibrary::class)->syncArticle((int) $article['id']);
            }
        });
        // Le circuit réagit à chaque modification du contenu (relecture, reprise, correction)
        $articles->onChange(fn (array $article, $user, array $fields) => $c->get(Workflow::class)->contentChanged($article, $user, $fields));
        // US11 : case cochée après la publication, l'alerte part aussitôt
        $articles->onChange(fn (array $article, $user, array $fields) => in_array('notify', $fields, true) ? $c->get(\App\Readers\Alerts\Alerts::class)->forArticle((int) $article['id']) : null);
        // Article publié corrigé : sa page se régénère dans les langues touchées (T053)
        $articles->onChange(function (array $article, $user, array $fields) use ($c) {
            if ($article['status'] === \App\Newsroom\Articles\Status::PUBLIE) {
                $langs = array_values(array_unique(array_map(fn ($f) => str_contains($f, '.') ? substr($f, 0, 2) : 'all', $fields)));
                $c->get(\App\Common\Cache\CacheInvalidator::class)->article((int) $article['id'], in_array('all', $langs, true) ? ['fr', 'en'] : $langs);
            }
        });
        // Adresse d'un article déjà publié modifiée (slug, rubrique) : l'ancienne redirige (FR-008)
        $articles->beforeChange(function (int $id) use ($c, $articles) {
            if (($articles->find($id)['first_published_at'] ?? null) === null) {
                return null;
            }
            $before = $c->get(ArticleUrls::class)->forArticle($id);

            return fn () => $c->get(Redirects::class)->track($before, $c->get(ArticleUrls::class)->forArticle($id));
        });

        return $articles;
    });
    $c->factory(Workflow::class, function (Container $c) {
        $workflow = new Workflow($c->get(PDO::class), $c->get(Clock::class), $c->get(Articles::class), $c->get(AuditLog::class), $c->get(SectionAccess::class));
        $workflow->addCheck(fn (array $article, array $translations) => $c->get(MediaLibrary::class)->problemsFor($article, $translations));
        foreach (['published', 'unpublished'] as $event) {
            $workflow->on($event, fn (array $article) => $c->get(\App\Common\Cache\CacheInvalidator::class)->article((int) $article['id']));
        }
        $workflow->on('published', fn (array $article) => $c->get(\App\Readers\Alerts\Alerts::class)->forArticle((int) $article['id'])); // US11 : alerte si cochée
        $workflow->on('moved', fn (array $article) => $c->get(\App\Common\Cache\CacheInvalidator::class)->article((int) $article['id'], ['fr', 'en'], [(int) $article['previous_section_id']]));
        $workflow->on('moved', function (array $article) use ($c) {
            if ($article['first_published_at'] !== null) {
                $urls = $c->get(ArticleUrls::class);
                $c->get(Redirects::class)->track($urls->forArticle((int) $article['id'], (int) $article['previous_section_id']), $urls->forArticle((int) $article['id']));
            }
        });

        return $workflow;
    });
    $c->factory(ImageProcessor::class, fn () => new ImageProcessor());
    $c->factory(MediaLibrary::class, fn (Container $c) => new MediaLibrary(
        $c->get(PDO::class),
        $c->get(Clock::class),
        $c->get(AuditLog::class),
        $c->get(ImageProcessor::class),
        $config->get('MEDIA_STORAGE_DIR', Kernel::ROOT . '/storage/media'),
        $config->get('MEDIA_PUBLIC_DIR', Kernel::ROOT . '/public/media'),
    ));
    $c->factory(Scheduler::class, fn (Container $c) => new Scheduler($c->get(PDO::class), $c->get(Clock::class)));
    $c->factory(ArticleNotes::class, fn (Container $c) => new ArticleNotes($c->get(PDO::class), $c->get(Clock::class)));
    $c->factory(ArticlePage::class, fn (Container $c) => new ArticlePage($c->get(PDO::class), $c->get(BlockRenderer::class), $c->get(MediaLibrary::class)->resolver()));
    $c->factory(Redirects::class, fn (Container $c) => new Redirects($c->get(PDO::class), $c->get(Clock::class)));
    $c->factory(ArticleUrls::class, fn (Container $c) => new ArticleUrls($c->get(PDO::class)));
    $c->factory(Sections::class, function (Container $c) {
        $sections = new Sections($c->get(PDO::class), $c->get(Clock::class), $c->get(AuditLog::class), $c->get(Redirects::class), $c->get(ArticleUrls::class));
        $sections->onChange(fn () => $c->get(\App\Common\Cache\CacheInvalidator::class)->all()); // menu de toutes les pages

        return $sections;
    });
    $c->factory(\App\Public\Listings::class, fn (Container $c) => new \App\Public\Listings($c->get(PDO::class)));
    $c->factory(\App\Newsroom\FrontPage::class, function (Container $c) {
        $front = new \App\Newsroom\FrontPage($c->get(PDO::class), $c->get(Clock::class), $c->get(AuditLog::class), $c->get(\App\Public\Listings::class));
        $front->onChange(fn () => $c->get(\App\Common\Cache\CacheInvalidator::class)->home());

        return $front;
    });
    $c->factory(\App\Newsroom\Taxonomy\Authors::class, fn (Container $c) => new \App\Newsroom\Taxonomy\Authors($c->get(PDO::class), $c->get(Clock::class), $c->get(AuditLog::class)));
    $c->factory(\App\Newsroom\Taxonomy\Dossiers::class, fn (Container $c) => new \App\Newsroom\Taxonomy\Dossiers($c->get(PDO::class), $c->get(Clock::class), $c->get(AuditLog::class), $c->get(Redirects::class)));
    $c->factory(\App\Newsroom\Articles\ArticleLinks::class, fn (Container $c) => new \App\Newsroom\Articles\ArticleLinks($c->get(Articles::class), $c->get(Tags::class), $c->get(\App\Newsroom\Taxonomy\Authors::class), $c->get(AuditLog::class)));
    $c->factory(\App\Newsroom\Briefs\Briefs::class, function (Container $c) {
        $briefs = new \App\Newsroom\Briefs\Briefs($c->get(PDO::class), $c->get(Clock::class), $c->get(AuditLog::class), $c->get(HtmlCleaner::class), $c->get(\App\Newsroom\Corrections\Corrections::class));
        $briefs->onChange(fn () => $c->get(\App\Common\Cache\CacheInvalidator::class)->wire());
        $briefs->onChange(fn (string $event, int $id) => $event === 'published' ? $c->get(\App\Readers\Alerts\Alerts::class)->forBrief($id) : null); // US11 : alerte si cochée

        return $briefs;
    });
    $c->factory(\App\Common\Cache\PageCache::class, fn () => new \App\Common\Cache\PageCache(
        (string) $config->get('PAGE_CACHE_DIR', $config->get('APP_ENV') === 'test' ? '' : Kernel::ROOT . '/public/cache'),
    ));
    $c->factory(\App\Common\Cache\CacheMiddleware::class, fn (Container $c) => new \App\Common\Cache\CacheMiddleware($c->get(\App\Common\Cache\PageCache::class), $c->get(Session::class)));
    // US9 : mentions de correction et droits de réponse ; une mention ou une réponse publiée refait la page
    $c->factory(\App\Newsroom\Corrections\Corrections::class, function (Container $c) {
        $corrections = new \App\Newsroom\Corrections\Corrections($c->get(PDO::class), $c->get(Clock::class), $c->get(AuditLog::class));
        $corrections->onChange(function (string $type, int $id) use ($c) {
            $cache = $c->get(\App\Common\Cache\CacheInvalidator::class);
            $type === 'brief' ? $cache->wire() : $cache->article($id);
        });

        return $corrections;
    });
    $c->factory(\App\Newsroom\Corrections\RightOfReply::class, function (Container $c) use ($config) {
        $replies = new \App\Newsroom\Corrections\RightOfReply($c->get(PDO::class), $c->get(Clock::class), $c->get(AuditLog::class), $c->get(Mailer::class), (string) $config->get('APP_URL'), $config->int('REPLY_DELAY_DAYS', 3));
        $replies->onChange(fn (int $articleId) => $c->get(\App\Common\Cache\CacheInvalidator::class)->article($articleId));

        return $replies;
    });
    // Direct (US14, V3) : fichiers JSON statiques relus par site.js toutes les 15 s
    $c->factory(\App\Newsroom\Live\Lives::class, fn (Container $c) => new \App\Newsroom\Live\Lives($c->get(PDO::class), $c->get(Clock::class), $c->get(AuditLog::class), $c->get(HtmlCleaner::class), ((string) $config->get('LIVE_DIR', '') ?: Kernel::ROOT . '/public/direct'), $c->get(\App\Common\Cache\PageCache::class)));
    $c->factory(\App\Common\Cache\CacheInvalidator::class, fn (Container $c) => new \App\Common\Cache\CacheInvalidator($c->get(\App\Common\Cache\PageCache::class), $c->get(ArticleUrls::class), $c->get(PDO::class)));
    // Statistiques d'audience (US15) ; la conversion du paywall arrivera avec l'abonnement (ConversionSource)
    $c->factory(\App\Public\Metrics\AudienceReport::class, fn (Container $c) => new \App\Public\Metrics\AudienceReport($c->get(PDO::class), $c->get(Clock::class), $c->has(\App\Public\Metrics\ConversionSource::class) ? $c->get(\App\Public\Metrics\ConversionSource::class) : null));
    $c->factory(\App\Public\Metrics\Http\AudienceController::class, fn (Container $c) => new \App\Public\Metrics\Http\AudienceController($c->get(BackOfficeView::class), $c->get(\App\Public\Metrics\AudienceReport::class), $c->get(\App\Common\Features::class), $c->get(PDO::class)));
    $c->factory(\App\Public\Metrics\Audience::class, function (Container $c) use ($config) {
        $audience = new \App\Public\Metrics\Audience($c->get(PDO::class), $c->get(Clock::class), $c->get(\App\Public\Listings::class), (string) $config->get('METRICS_DIR', Kernel::ROOT . '/storage/metrics'));
        $audience->onMostReadChange(fn () => $c->get(\App\Common\Cache\CacheInvalidator::class)->home());

        return $audience;
    });
    // Publicité (US13)
    $c->factory(\App\Ads\Campaigns::class, fn (Container $c) => new \App\Ads\Campaigns($c->get(PDO::class), $c->get(Clock::class), $c->get(AuditLog::class), $c->get(\App\Newsroom\Media\ImageProcessor::class), (string) $config->get('ADS_DIR', Kernel::ROOT . '/public/pub'), (string) $config->get('ADS_URL', '/pub')));
    $c->factory(\App\Ads\AdStats::class, fn (Container $c) => new \App\Ads\AdStats($c->get(PDO::class), $c->get(Clock::class), (string) $config->get('METRICS_DIR', Kernel::ROOT . '/storage/metrics')));
    $c->factory(\App\Public\Seo::class, fn () => new \App\Public\Seo((string) $config->get('APP_URL')));
    $c->factory(\App\Public\FeedsController::class, fn (Container $c) => new \App\Public\FeedsController($c->get(PDO::class), $c->get(Clock::class), $c->get(\App\Public\Listings::class), $c->get(\App\Public\ArticleUrls::class), (string) $config->get('APP_URL')));
    // Comptes lecteurs (phase 15)
    $c->factory(\App\Readers\Accounts\Readers::class, fn (Container $c) => new \App\Readers\Accounts\Readers($c->get(PDO::class), $c->get(Clock::class), $c->get(Passwords::class), $c->get(OtpProvider::class), $c->get(Mailer::class), (string) $config->get('APP_URL')));
    $c->factory(\App\Readers\Comments\Comments::class, fn (Container $c) => new \App\Readers\Comments\Comments($c->get(PDO::class), $c->get(Clock::class), $c->get(AuditLog::class), (string) $config->get('APP_KEY')));
    $c->factory(\App\Readers\Comments\Http\CommentsController::class, fn (Container $c) => new \App\Readers\Comments\Http\CommentsController($c->get(\Slim\Views\Twig::class), $c->get(\App\Readers\Comments\Comments::class), $c->get(Session::class), $c->get(PDO::class), $c->get(\App\Public\ArticleUrls::class)));
    $c->factory(\App\Readers\Comments\Http\ModerationController::class, fn (Container $c) => new \App\Readers\Comments\Http\ModerationController($c->get(BackOfficeView::class), $c->get(\App\Readers\Comments\Comments::class), $c->get(Session::class)));
    // Lettres et alertes (US11) : envoi en masse par SMTP en paquets, notifications web sans contenu (VAPID)
    $c->factory(\App\Integrations\Mail\BulkMailer::class, fn () => $config->get('MAIL_HOST')
        ? new \App\Integrations\Mail\SmtpBulkMailer((string) $config->get('MAIL_HOST'), (int) $config->get('MAIL_PORT', '465'), (string) $config->get('MAIL_ENCRYPTION', 'ssl'), (string) $config->get('MAIL_USERNAME', ''), (string) $config->get('MAIL_PASSWORD', ''), ((string) $config->get('NEWSLETTER_FROM') ?: (string) $config->get('MAIL_FROM', 'noreply@localhost')), (string) $config->get('MAIL_FROM_NAME', 'La Dépêche du Septentrion'))
        : new \App\Integrations\Mail\LogBulkMailer(Kernel::ROOT . '/storage/logs/lettres.log'));
    $c->factory(\App\Integrations\Push\Vapid::class, fn () => new \App\Integrations\Push\Vapid((string) $config->get('VAPID_PUBLIC_KEY', ''), (string) $config->get('VAPID_PRIVATE_KEY', ''), ((string) $config->get('VAPID_SUBJECT') ?: 'mailto:' . $config->get('MAIL_FROM', 'noreply@localhost'))));
    $c->factory(\App\Integrations\Push\PushSender::class, fn (Container $c) => new \App\Integrations\Push\VapidPushSender($c->get(\App\Integrations\Push\Vapid::class)));
    $c->factory(\App\Readers\Newsletters\Newsletters::class, fn (Container $c) => new \App\Readers\Newsletters\Newsletters($c->get(PDO::class), $c->get(Clock::class), $c->get(Mailer::class), (string) $config->get('APP_URL'), (string) $config->get('APP_KEY')));
    $c->factory(\App\Readers\Newsletters\LetterRenderer::class, fn (Container $c) => new \App\Readers\Newsletters\LetterRenderer($c->get(\Slim\Views\Twig::class)->getEnvironment(), $c->get(PDO::class), (string) $config->get('APP_URL')));
    $c->factory(\App\Readers\Newsletters\Editions::class, fn (Container $c) => new \App\Readers\Newsletters\Editions($c->get(PDO::class), $c->get(Clock::class), $c->get(AuditLog::class), $c->get(\App\Common\Jobs\Queue::class), $c->get(\App\Public\Listings::class), $c->get(\App\Readers\Newsletters\Newsletters::class), $c->get(\App\Integrations\Mail\BulkMailer::class), $c->get(\App\Readers\Newsletters\LetterRenderer::class), (int) ($config->get('NEWSLETTER_PER_MINUTE') ?: '60')));
    $c->factory(\App\Readers\Alerts\Alerts::class, fn (Container $c) => new \App\Readers\Alerts\Alerts($c->get(PDO::class), $c->get(Clock::class), $c->get(\App\Common\Jobs\Queue::class), $c->get(\App\Common\Features::class), $c->get(\App\Integrations\Push\Vapid::class), $c->get(\App\Integrations\Push\PushSender::class), $c->get(ArticleUrls::class), $c->get(AuditLog::class), ((string) $config->get('ALERTS_DIR') ?: Kernel::ROOT . '/public/alertes')));
    $c->factory(\App\Readers\Accounts\Http\AccountController::class, fn (Container $c) => new \App\Readers\Accounts\Http\AccountController($c->get(\Slim\Views\Twig::class), $c->get(\App\Readers\Accounts\Readers::class), $c->get(Session::class), $c->get(\App\Public\Listings::class)));
    $c->factory(\App\Public\Search::class, fn (Container $c) => new \App\Public\Search($c->get(PDO::class), $c->get(\App\Public\Listings::class)));
    // US18 : reprise des contenus (T068)
    $c->factory(\App\Import\ImageFetcher::class, fn () => new \App\Import\CurlImageFetcher());
    $c->factory(\App\Import\Reprise::class, fn (Container $c) => new \App\Import\Reprise(
        $c->get(PDO::class),
        $c->get(Clock::class),
        $c->get(AuditLog::class),
        $c->get(\App\Common\Jobs\Queue::class),
        $c->get(Users::class),
        $c->get(Articles::class),
        $c->get(Workflow::class),
        $c->get(MediaLibrary::class),
        $c->get(Tags::class),
        $c->get(\App\Newsroom\Taxonomy\Authors::class),
        $c->get(BlockCleaner::class),
        $c->get(BlockRenderer::class),
        $c->get(HtmlCleaner::class),
        $c->get(\App\Import\ImageFetcher::class),
        $c->get(ArticleUrls::class),
        $c->get(Redirects::class),
        (string) $config->get('IMPORT_DIR', Kernel::ROOT . '/storage/imports'),
    ));
    $c->factory(Tags::class, fn (Container $c) => new Tags($c->get(PDO::class), $c->get(Clock::class), $c->get(AuditLog::class), $c->get(Redirects::class)));
    // US12 : abonnement, paiements, édition du jour
    (require __DIR__ . '/services_abonnement.php')($c, $config);
    // T102 : sauvegarde de la base hors web, 14 jours gardés
    $c->factory(\App\Common\Backup\Backup::class, fn () => new \App\Common\Backup\Backup($c->get(PDO::class), (string) ($config->get('BACKUP_DIR') ?: \App\Kernel::ROOT . '/storage/sauvegardes'), (int) ($config->get('BACKUP_KEEP') ?: 14)));
};
