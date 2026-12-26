<?php

declare(strict_types=1);

namespace App;

use App\Common\Clock;
use App\Common\Config;
use App\Common\Container;
use App\Common\Database\Connection;
use App\Common\Database\Migrator;
use App\Common\Features;
use App\Common\Http\Csrf;
use App\Common\Http\Session;
use App\Common\Jobs\Queue;
use Closure;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpNotFoundException;
use Slim\Factory\AppFactory;
use Slim\Views\Twig;
use Throwable;

/**
 * Fabrique l'application. public/index.php l'appelle avec la configuration du .env ;
 * les tests l'appellent avec une base SQLite en mémoire et des services remplacés.
 */
final class Kernel
{
    public const ROOT = __DIR__ . '/..';

    /** @param array<string, Closure(Container):mixed|object> $overrides */
    public static function create(Config $config, array $overrides = []): App
    {
        $container = self::container($config);
        \App\Common\Rbac\Roles::$smsLogin = $config->get('LOGIN_SMS_CODE') === '1';
        foreach ($overrides as $id => $service) {
            $service instanceof Closure ? $container->factory($id, $service) : $container->set($id, $service);
        }

        AppFactory::setContainer($container);
        $app = AppFactory::create();

        (require __DIR__ . '/routes.php')($app, $container);

        $app->addBodyParsingMiddleware();
        $app->add(new Csrf($container->get(Session::class), ['/_deploy/', '/webhooks/', ...\App\Readers\Newsletters\NewsletterUrls::csrfExempt()]));
        $app->addRoutingMiddleware();
        self::errors($app, $container, $config);

        return $app;
    }

    public static function container(Config $config): Container
    {
        $c = new Container();
        $c->set(Config::class, $config);
        $c->factory(Clock::class, fn () => new Clock());
        $c->factory(\PDO::class, fn () => Connection::fromConfig($config));
        $c->factory(Features::class, fn () => Features::fromConfig($config));
        $c->factory(Migrator::class, fn (Container $c) => new Migrator($c->get(\PDO::class), self::ROOT . '/database/migrations'));
        $c->factory(Queue::class, fn (Container $c) => new Queue($c->get(\PDO::class), $c->get(Clock::class)));
        $c->factory(Session::class, fn () => Session::native(str_starts_with($config->get('APP_URL'), 'https://')));
        $c->factory(Twig::class, function (Container $c) use ($config) {
            $cache = $config->get('APP_ENV') === 'production' ? self::ROOT . '/storage/cache/twig' : false;
            $twig = Twig::create(self::ROOT . '/templates', ['cache' => $cache, 'strict_variables' => $config->get('APP_ENV') === 'test']);
            $session = $c->get(Session::class);
            $env = $twig->getEnvironment();
            $env->addGlobal('features', $c->get(Features::class));
            $env->addGlobal('app_url', rtrim($config->get('APP_URL'), '/'));
            // Clé publique des alertes (US11) : vide avant la V2 ou sans clés VAPID, et le bouton n'apparaît pas
            $env->addGlobal('alerts_key', $c->get(Features::class)->enabled(Features::V2) && $config->get('VAPID_PRIVATE_KEY') !== '' ? (string) $config->get('VAPID_PUBLIC_KEY') : '');
            $env->addFunction(new \Twig\TwigFunction('csrf_token', fn () => $session->csrfToken()));
            $env->addFunction(new \Twig\TwigFunction('flashes', fn () => $session->takeFlash()));
            // Fichiers statiques versionnés par leur date : un CSS ou JS changé n'est pas servi depuis le cache du navigateur
            $env->addFunction(new \Twig\TwigFunction('asset', function (string $path): string {
                $file = self::ROOT . '/public' . $path;

                return is_file($file) ? $path . '?v=' . filemtime($file) : $path;
            }));
            // Image d'une carte d'article (accueil, rubriques) : tailles WebP de la médiathèque, ou null
            $env->addFunction(new \Twig\TwigFunction('image', function (mixed $id, string $lang = 'fr') use ($c): ?array {
                static $resolve = null;
                if (!$id) {
                    return null;
                }
                $resolve ??= $c->get(\App\Newsroom\Media\MediaLibrary::class)->resolver();

                return $resolve((int) $id, $lang);
            }));
            $env->addFilter(new \Twig\TwigFilter('local', fn (?string $utc, string $format = 'd/m/Y H:i') => \App\Common\Time::local($utc, $format)));

            return $twig;
        });
        (require __DIR__ . '/services.php')($c, $config);

        return $c;
    }

    private static function errors(App $app, Container $container, Config $config): void
    {
        $display = in_array($config->get('APP_ENV'), ['local', 'test'], true);
        $errors = $app->addErrorMiddleware($display, true, true);

        $page = function (int $status, string $template) use ($app, $container): Closure {
            return function (ServerRequestInterface $request) use ($app, $container, $status, $template): ResponseInterface {
                $response = $app->getResponseFactory()->createResponse($status);
                $lang = str_starts_with($request->getUri()->getPath(), '/en/') ? 'en' : 'fr';

                return $container->get(Twig::class)->render($response, $template, ['lang' => $lang]);
            };
        };
        // Ancienne adresse d'une page renommée ou déplacée : redirection permanente (FR-008)
        $notFound = $page(404, 'errors/404.twig');
        $errors->setErrorHandler(HttpNotFoundException::class, function (ServerRequestInterface $request) use ($app, $container, $notFound): ResponseInterface {
            if ($request->getMethod() === 'GET' || $request->getMethod() === 'HEAD') {
                $target = $container->get(\App\Public\Redirects::class)->find($request->getUri()->getPath());
                if ($target !== null) {
                    return $app->getResponseFactory()->createResponse(301)->withHeader('Location', $target);
                }
            }

            return $notFound($request);
        });
        $errors->setErrorHandler(HttpForbiddenException::class, $page(403, 'errors/403.twig'));
        if (!$display) {
            $default = $page(500, 'errors/500.twig');
            $errors->setDefaultErrorHandler(function (ServerRequestInterface $request, Throwable $e) use ($default) {
                error_log((string) $e);

                return $default($request);
            });
        }
    }
}
