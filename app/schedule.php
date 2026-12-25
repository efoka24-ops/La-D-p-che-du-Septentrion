<?php

declare(strict_types=1);

use App\Common\Container;
use App\Newsroom\Workflow;

/**
 * Tâches périodiques du cron (bin/cron.php, chaque minute), lancées avant la file de jobs.
 * « every » en secondes ; « at » une fois par jour, heure du Cameroun.
 *
 * @return list<array{name: string, every?: int, at?: string, run: callable(): mixed}>
 */
return static function (Container $c): array {
    return [
        // US3 : publication programmée à 1 minute près (FR-004, SC-003)
        ['name' => 'publication_programmee', 'every' => 50, 'run' => fn () => $c->get(Workflow::class)->publishDue()],
        // US3 : brouillons supprimés après 30 jours de corbeille
        ['name' => 'purge_corbeille', 'at' => '02:30', 'run' => fn () => $c->get(Workflow::class)->purgeTrash()],
        // US1 : mesure d'audience sans cookie (T054, FR-015)
        ['name' => 'audience_import', 'every' => 300, 'run' => fn () => $c->get(\App\Public\Metrics\Audience::class)->import()],
        ['name' => 'plus_lus', 'every' => 900, 'run' => fn () => $c->get(\App\Public\Metrics\Audience::class)->refreshMostRead()],
        // US13 : campagnes en cours (fichier statique lu par le site) et statistiques par jour
        ['name' => 'pub_actives', 'every' => 300, 'run' => fn () => $c->get(\App\Ads\Campaigns::class)->publishActive()],
        ['name' => 'pub_stats', 'every' => 300, 'run' => fn () => $c->get(\App\Ads\AdStats::class)->import()],
        // US9 : rappel la veille de l'échéance d'un droit de réponse
        ['name' => 'droits_de_reponse_rappel', 'every' => 3600, 'run' => fn () => $c->get(\App\Newsroom\Corrections\RightOfReply::class)->remindDue()],
        // T102 : sauvegarde de la base chaque nuit (fichiers gardés 14 jours, hors web)
        ['name' => 'sauvegarde', 'at' => '01:30', 'run' => fn () => $c->get(\App\Common\Backup\Backup::class)->dump()],
        ['name' => 'audience_nuit', 'at' => '03:00', 'run' => fn () => $c->get(\App\Public\Metrics\Audience::class)->nightly()],
        // US11 : lettre du matin programmée (partie à 7 h, heure du Cameroun) et lettres de rubrique de 7 h ; rien avant la V2
        ['name' => 'lettres', 'every' => 50, 'run' => fn () => $c->get(\App\Common\Features::class)->enabled('v2') ? $c->get(\App\Readers\Newsletters\Editions::class)->startDue() : 0],
        // US12 : renouvellements (J-3, J0, grâce), rapprochement des paiements, préavis de prix, édition PDF à 6 h ; rien avant la V2
        ['name' => 'renouvellements', 'every' => 900, 'run' => fn () => $c->get(\App\Common\Features::class)->enabled('v2') ? $c->get(\App\Readers\Subscriptions\Subscriptions::class)->runRenewals() : 0],
        ['name' => 'paiements_rapprochement', 'every' => 300, 'run' => fn () => $c->get(\App\Common\Features::class)->enabled('v2') ? $c->get(\App\Readers\Subscriptions\Subscriptions::class)->reconcile() : 0],
        ['name' => 'prix_preavis', 'every' => 3600, 'run' => fn () => $c->get(\App\Common\Features::class)->enabled('v2') ? $c->get(\App\Readers\Subscriptions\Plans::class)->sendNotices() : 0],
        ['name' => 'edition_du_jour_fr', 'at' => '06:00', 'run' => fn () => $c->get(\App\Common\Features::class)->enabled('v2') ? $c->get(\App\Integrations\Pdf\DailyEdition::class)->runToday('fr') : 0],
        ['name' => 'edition_du_jour_en', 'at' => '06:05', 'run' => fn () => $c->get(\App\Common\Features::class)->enabled('v2') ? $c->get(\App\Integrations\Pdf\DailyEdition::class)->runToday('en') : 0],
        ['name' => 'lettres_rubrique', 'at' => \App\Readers\Newsletters\Editions::SEND_HOUR, 'run' => fn () => $c->get(\App\Common\Features::class)->enabled('v2') ? $c->get(\App\Readers\Newsletters\Editions::class)->sectionLetters() : 0],
    ];
};
