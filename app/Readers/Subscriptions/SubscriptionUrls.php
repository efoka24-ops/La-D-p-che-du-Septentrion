<?php

declare(strict_types=1);

namespace App\Readers\Subscriptions;

/** Adresses de l'abonnement par langue : /abonnement en français, /en/subscribe en anglais. */
final class SubscriptionUrls
{
    private const PATHS = [
        'fr' => [
            'offer' => '/abonnement', 'subscribe' => '/abonnement/souscrire', 'trial' => '/abonnement/essai',
            'payment' => '/abonnement/paiement', 'rest' => '/abonnement/suite',
            'account' => '/compte/abonnement', 'members' => '/compte/abonnement/membres', 'cancel' => '/compte/abonnement/resilier',
            'receipts' => '/compte/abonnement/recus', 'edition' => '/edition-du-jour',
        ],
        'en' => [
            'offer' => '/en/subscribe', 'subscribe' => '/en/subscribe/start', 'trial' => '/en/subscribe/trial',
            'payment' => '/en/subscribe/payment', 'rest' => '/en/subscribe/rest',
            'account' => '/en/account/subscription', 'members' => '/en/account/subscription/members', 'cancel' => '/en/account/subscription/cancel',
            'receipts' => '/en/account/subscription/receipts', 'edition' => '/en/daily-edition',
        ],
    ];

    public const WEBHOOK = '/webhooks/apisungku';

    public static function to(string $lang, string $page): string
    {
        return self::PATHS[$lang === 'en' ? 'en' : 'fr'][$page];
    }

    /** @return array<string, string> */
    public static function all(string $lang): array
    {
        return self::PATHS[$lang === 'en' ? 'en' : 'fr'];
    }
}
