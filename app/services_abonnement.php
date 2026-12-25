<?php

declare(strict_types=1);

use App\Common\Audit\AuditLog;
use App\Common\Auth\Users;
use App\Common\Clock;
use App\Common\Config;
use App\Common\Container;
use App\Common\Http\Session;
use App\Common\Mail\Mailer;
use App\Integrations\Payments\ApisungkuClient;
use App\Integrations\Payments\PaymentGateway;
use App\Integrations\Pdf\DailyEdition;
use App\Integrations\Teeeotp\SmsSender;
use App\Integrations\Teeeotp\TeeeSmsClient;
use App\Kernel;
use App\Readers\Subscriptions\BankTransfers;
use App\Readers\Subscriptions\Paywall;
use App\Readers\Subscriptions\Plans;
use App\Readers\Subscriptions\Receipts;
use App\Readers\Subscriptions\Subscriptions;

/**
 * Services de l'abonnement (US12) : passerelle apisungku, SMS teeeotp, formules et prix, virements,
 * paywall, édition PDF du jour. Inclus depuis services.php.
 */
return static function (Container $c, Config $config): void {
    $c->factory(PaymentGateway::class, fn () => new ApisungkuClient(
        (string) $config->get('APISUNGKU_URL', 'https://trugroup.cm/apisungku'),
        (string) $config->get('APISUNGKU_KEY'),
        (string) $config->get('APISUNGKU_WEBHOOK_SECRET'),
    ));
    $c->factory(SmsSender::class, fn () => new TeeeSmsClient(
        (string) $config->get('TEEEOTP_URL', 'https://trugroup.cm/teeeotp'),
        (string) $config->get('TEEEOTP_API_KEY'),
        Kernel::ROOT . '/storage/logs/sms.log',
    ));
    $appUrl = (string) $config->get('APP_URL');
    $c->factory(Plans::class, fn (Container $c) => new Plans($c->get(PDO::class), $c->get(Clock::class), $c->get(AuditLog::class), $c->get(Mailer::class), $c->get(SmsSender::class), $c->get(Users::class), $appUrl));
    $c->factory(Receipts::class, fn (Container $c) => new Receipts($c->get(PDO::class), $c->get(Clock::class), $c->get(Mailer::class), $c->get(SmsSender::class), $appUrl));
    $c->factory(Subscriptions::class, fn (Container $c) => new Subscriptions(
        $c->get(PDO::class), $c->get(Clock::class), $c->get(PaymentGateway::class), $c->get(Plans::class), $c->get(Receipts::class),
        $c->get(Mailer::class), $c->get(SmsSender::class), $c->get(Users::class), (string) $config->get('APP_KEY'), $appUrl,
    ));
    // Justificatifs de virement hors de la racine web
    $c->factory(BankTransfers::class, fn (Container $c) => new BankTransfers(
        $c->get(PDO::class), $c->get(Clock::class), $c->get(AuditLog::class), $c->get(Receipts::class),
        ((string) $config->get('SUBSCRIPTION_PROOF_DIR')) ?: Kernel::ROOT . '/storage/justificatifs',
    ));
    $c->factory(Paywall::class, fn (Container $c) => new Paywall($c->get(PDO::class), $c->get(Clock::class), $c->get(\App\Common\Features::class), $c->get(\App\Public\ArticlePage::class), $c->get(AuditLog::class)));
    // Édition PDF du jour, hors de la racine web, servie après contrôle de la formule
    $c->factory(DailyEdition::class, fn (Container $c) => new DailyEdition(
        $c->get(PDO::class), $c->get(Clock::class), $c->get(\App\Newsroom\Blocks\BlockRenderer::class),
        ((string) $config->get('EDITION_DIR')) ?: Kernel::ROOT . '/storage/editions',
        $config->bool('EDITION_COMPRESS', true),
        $appUrl,
    ));
    $c->factory(\App\Readers\Subscriptions\Http\SubscriptionController::class, fn (Container $c) => new \App\Readers\Subscriptions\Http\SubscriptionController(
        $c->get(\Slim\Views\Twig::class), $c->get(PDO::class), $c->get(Session::class), $c->get(\App\Public\Listings::class),
        $c->get(Subscriptions::class), $c->get(Plans::class), $c->get(Paywall::class), $c->get(DailyEdition::class),
    ));
    $c->factory(\App\Readers\Subscriptions\Http\BackOfficeController::class, fn (Container $c) => new \App\Readers\Subscriptions\Http\BackOfficeController(
        $c->get(PDO::class), $c->get(Session::class), $c->get(Plans::class), $c->get(BankTransfers::class), $c->get(Paywall::class),
        $c->get(\App\Common\Cache\CacheInvalidator::class),
    ));
};
