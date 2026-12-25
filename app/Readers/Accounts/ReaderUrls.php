<?php

declare(strict_types=1);

namespace App\Readers\Accounts;

/** Adresses de l'espace lecteur par langue : /compte en français, /en/account en anglais. */
final class ReaderUrls
{
    private const PATHS = [
        'fr' => [
            'home' => '/compte', 'signup' => '/compte/inscription', 'login' => '/compte/connexion', 'logout' => '/compte/deconnexion',
            'verify' => '/compte/verification', 'resend' => '/compte/verification/renvoyer', 'email' => '/compte/email',
            'forgot' => '/compte/mot-de-passe', 'profile' => '/compte/profil', 'delete' => '/compte/suppression',
        ],
        'en' => [
            'home' => '/en/account', 'signup' => '/en/account/sign-up', 'login' => '/en/account/sign-in', 'logout' => '/en/account/sign-out',
            'verify' => '/en/account/verify', 'resend' => '/en/account/verify/resend', 'email' => '/en/account/email',
            'forgot' => '/en/account/password', 'profile' => '/en/account/profile', 'delete' => '/en/account/delete',
        ],
    ];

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
