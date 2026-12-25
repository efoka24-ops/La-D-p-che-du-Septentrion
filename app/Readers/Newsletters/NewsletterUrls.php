<?php

declare(strict_types=1);

namespace App\Readers\Newsletters;

/** Adresses publiques des lettres et des alertes, par langue. */
final class NewsletterUrls
{
    private const PATHS = [
        'fr' => ['home' => '/lettres', 'confirm' => '/lettres/confirmation', 'unsubscribe' => '/lettres/desabonnement'],
        'en' => ['home' => '/en/newsletters', 'confirm' => '/en/newsletters/confirm', 'unsubscribe' => '/en/newsletters/unsubscribe'],
    ];
    /** Inscription d'un navigateur aux alertes (appel du script, sans session). */
    public const ALERTS_SUBSCRIBE = '/alertes/abonnement';
    public const ALERTS_UNSUBSCRIBE = '/alertes/retrait';

    public static function to(string $lang, string $page): string
    {
        return self::PATHS[$lang === 'en' ? 'en' : 'fr'][$page];
    }

    /** Chemins qui s'authentifient par leur jeton ou n'ont pas de session : exemptés du jeton anti-CSRF. @return list<string> */
    public static function csrfExempt(): array
    {
        return [self::PATHS['fr']['confirm'] . '/', self::PATHS['fr']['unsubscribe'] . '/', self::PATHS['en']['confirm'] . '/', self::PATHS['en']['unsubscribe'] . '/', '/alertes/'];
    }
}
