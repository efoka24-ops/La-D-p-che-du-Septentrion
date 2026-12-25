<?php

declare(strict_types=1);

use App\Common\Auth\RequireLogin;
use App\Common\Container;
use App\Common\Features;
use App\Readers\Subscriptions\Http\BackOfficeController;
use App\Readers\Subscriptions\Http\SubscriptionController;
use App\Readers\Subscriptions\SubscriptionUrls;
use Slim\App;
use Slim\Exception\HttpNotFoundException;
use Slim\Interfaces\RouteCollectorProxyInterface as Group;

/**
 * Routes de l'abonnement (US12), incluses depuis routes.php avant les rubriques et articles (FastRoute).
 * Côté lecteur, seulement à partir de la V2 ; le back-office (prix, virements) existe dès maintenant.
 */
return static function (App $app, Container $c, Closure $to, Closure $can): void {
    $v2 = $c->get(Features::class)->enabled(Features::V2);
    $public = fn () => $c->get(SubscriptionController::class);

    // Notification de la passerelle : toujours déclarée (sinon l'adresse répondrait 405), 404 avant la V2
    $app->post(SubscriptionUrls::WEBHOOK, function ($rq, $rs) use ($v2, $public) {
        return $v2 ? $public()->webhook($rq, $rs) : throw new HttpNotFoundException($rq);
    });

    if ($v2) {
        foreach (['fr', 'en'] as $lang) {
            $u = SubscriptionUrls::all($lang);
            $app->get($u['offer'], fn ($rq, $rs) => $public()->offer($rq, $rs, $lang));
            $app->post($u['subscribe'], fn ($rq, $rs) => $public()->subscribe($rq, $rs, $lang));
            $app->post($u['trial'], fn ($rq, $rs) => $public()->trial($rq, $rs, $lang));
            $app->get($u['payment'] . '/{id:[0-9]+}', fn ($rq, $rs, $a) => $public()->payment($rq, $rs, $a, $lang));
            $app->get($u['rest'] . '/{id:[0-9]+}', fn ($rq, $rs, $a) => $public()->rest($rq, $rs, $a, $lang));
            $app->get($u['account'], fn ($rq, $rs) => $public()->account($rq, $rs, $lang));
            $app->post($u['members'], fn ($rq, $rs) => $public()->addMember($rq, $rs, $lang));
            $app->post($u['members'] . '/{id:[0-9]+}/' . ($lang === 'en' ? 'remove' : 'retirer'), fn ($rq, $rs, $a) => $public()->removeMember($rq, $rs, $a, $lang));
            $app->post($u['cancel'], fn ($rq, $rs) => $public()->cancel($rq, $rs, $lang));
            $app->get($u['receipts'] . '/{id:[0-9]+}', fn ($rq, $rs, $a) => $public()->receipt($rq, $rs, $a, $lang));
            $app->get($u['edition'], fn ($rq, $rs) => $public()->edition($rq, $rs, $lang));
            $app->get($u['edition'] . '/{day:[0-9]{4}-[0-9]{2}-[0-9]{2}}.pdf', fn ($rq, $rs, $a) => $public()->editionPdf($rq, $rs, $a, $lang));
        }
    }

    // Back-office : le commercial propose et enregistre, le directeur de la publication valide les prix
    $bo = fn () => $c->get(BackOfficeController::class);
    $app->group('/redaction/monetisation', function (Group $g) use ($to, $can, $bo) {
        $g->post('/prix', $to($bo, 'propose'))->add($can('monetisation.manage'));
        $g->post('/prix/{id:[0-9]+}/decision', $to($bo, 'decide'))->add($can('prices.validate'));
        $g->post('/reglages', $to($bo, 'settings'))->add($can('monetisation.manage'));
        $g->get('/paiements.csv', $to($bo, 'export'))->add($can('monetisation.read'));
        $g->post('/virements', $to($bo, 'recordTransfer'))->add($can('monetisation.manage'));
        $g->post('/virements/{id:[0-9]+}/annuler', $to($bo, 'cancelTransfer'))->add($can('monetisation.manage'));
        $g->get('/virements/{id:[0-9]+}/justificatif', $to($bo, 'proof'))->add($can('monetisation.read'));
    })->add(fn ($rq, $handler) => $c->get(RequireLogin::class)->process($rq, $handler));
};
