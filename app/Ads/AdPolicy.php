<?php

declare(strict_types=1);

namespace App\Ads;

/**
 * Qui voit la publicité (US13, scénario 2). Au MVP, tout le monde ; dès US12, les formules
 * Intégral et Entreprise en sont dispensées : la connexion pose le cookie COOKIE et site.js
 * ne demande alors aucune campagne (les pages en cache restent les mêmes pour tous).
 */
final class AdPolicy
{
    public const COOKIE = 'dds_sans_pub';
    public const PLANS_WITHOUT_ADS = ['integral', 'entreprise'];

    public static function showsAds(?string $plan): bool
    {
        return !in_array($plan, self::PLANS_WITHOUT_ADS, true);
    }
}
