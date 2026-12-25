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
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Views\Twig;

/**
 * Services des modules métier, ajoutés au fil des phases.
 * Chaque module déclare ici ses fabriques ; les tests peuvent les remplacer.
 */
return static function (Container $c, Config $config): void {
    // Intégrations
    $c->factory(OtpProvider::class, fn () => new TeeeOtpClient($config->get('TEEEOTP_URL', 'https://trugroup.cm/teeeotp'), $config->get('TEEEOTP_API_KEY')));
    $c->factory(Mailer::class, fn () => new LogMailer(Kernel::ROOT . '/storage/logs/mail.log', $config->get('MAIL_FROM', 'redaction@localhost')));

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
    ));
    $c->factory(BackOfficeView::class, fn (Container $c) => new BackOfficeView($c->get(Twig::class)));
};
