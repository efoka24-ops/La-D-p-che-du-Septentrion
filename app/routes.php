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
use App\Newsroom\Http\DashboardController;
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

    $home = fn () => new HomeController($c->get(Twig::class), $c->get(PDO::class));
    $login = fn () => new LoginController(
        $c->get(BackOfficeView::class), $c->get(Session::class), $c->get(Authenticator::class), $c->get(SmsCode::class),
        $c->get(BackupCodes::class), $c->get(Users::class), $c->get(AuditLog::class), $c->get(Clock::class),
    );
    $invitation = fn () => new InvitationController($c->get(BackOfficeView::class), $c->get(RoleAssignment::class), $c->get(Session::class));
    $installation = fn () => new InstallationController($c->get(BackOfficeView::class), $c->get(Installation::class));
    $dashboard = fn () => new DashboardController($c->get(BackOfficeView::class));
    $monetisation = fn () => new MonetisationController($c->get(BackOfficeView::class));
    $users = fn () => new UsersController($c->get(BackOfficeView::class), $c->get(Users::class), $c->get(RoleAssignment::class), $c->get(Session::class), $c->get(PDO::class));
    $audit = fn () => new AuditController($c->get(BackOfficeView::class), $c->get(AuditLog::class));
    $can = fn (string $permission) => new RequirePermission($permission);

    // Site public, français à la racine, anglais sous /en/
    $app->get('/', fn ($rq, $rs) => $home()->index($rq, $rs, 'fr'));
    $app->get('/en/', fn ($rq, $rs) => $home()->index($rq, $rs, 'en'));
    $app->redirect('/en', '/en/', 301);

    // Supervision : répond sans toucher à la base
    $app->get('/sante', function ($rq, $rs) {
        $rs->getBody()->write('ok');

        return $rs->withHeader('Content-Type', 'text/plain');
    });

    // Déploiement et installation sans SSH
    $app->post('/_deploy/migrate', fn ($rq, $rs) => (new DeployController($c->get(Config::class), $c->get(Migrator::class)))->migrate($rq, $rs));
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
    $app->group('/redaction', function (Group $bo) use ($to, $can, $login, $dashboard, $monetisation, $users, $audit) {
        $bo->get('', $to($login, 'home'));
        $bo->get('/tableau-de-bord', $to($dashboard, 'index'))->add($can('editorial.read'));
        $bo->get('/monetisation', $to($monetisation, 'index'))->add($can('monetisation.read'));

        $bo->get('/utilisateurs', $to($users, 'index'))->add($can('users.manage'));
        $bo->post('/utilisateurs/invitations', $to($users, 'invite'))->add($can('users.manage'));
        $bo->post('/utilisateurs/{id:[0-9]+}/roles', $to($users, 'setRoles'))->add($can('users.manage'));
        $bo->post('/utilisateurs/{id:[0-9]+}/suspendre', $to($users, 'suspend'))->add($can('users.manage'));
        $bo->post('/utilisateurs/{id:[0-9]+}/reactiver', $to($users, 'reactivate'))->add($can('users.manage'));

        $bo->get('/audit', $to($audit, 'index'))->add($can('audit.read'));
    })->add(fn ($rq, $handler) => $c->get(RequireLogin::class)->process($rq, $handler));
};
