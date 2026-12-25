<?php

declare(strict_types=1);

namespace App\Public\Metrics;

/**
 * Point d'extension pour la conversion du paywall (US15) : l'abonnement (US12) fournira une implémentation
 * qui compte les affichages du paywall et les souscriptions de la période. Sans implémentation, l'écran
 * d'audience indique que la mesure arrive avec l'abonnement.
 */
interface ConversionSource
{
    /**
     * Dates au format AAAA-MM-JJ, bornes comprises.
     *
     * @return array{paywall_views: int, subscriptions: int}
     */
    public function conversions(string $from, string $to, ?int $section = null, ?int $article = null): array;
}
