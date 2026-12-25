<?php

declare(strict_types=1);

namespace App\Readers\Accounts;

/** Saisie ou action refusée ; la clé donne le message dans la langue de la page. */
final class ReaderRefused extends \DomainException
{
    private const MESSAGES = [
        'name' => ['Indiquez votre nom (80 caractères au plus, sans balise).', 'Enter your name (80 characters at most, no tags).'],
        'email' => ['Adresse e-mail invalide.', 'Invalid e-mail address.'],
        'email_taken' => ['Cette adresse e-mail est déjà utilisée.', 'This e-mail address is already in use.'],
        'phone' => ['Numéro camerounais attendu (9 chiffres, par exemple 699 00 11 22).', 'A Cameroonian number is expected (9 digits, e.g. 699 00 11 22).'],
        'phone_taken' => ['Ce numéro est déjà utilisé par un autre compte.', 'This number is already used by another account.'],
        'password_short' => ['Le mot de passe doit compter au moins 12 caractères.', 'The password must have at least 12 characters.'],
        'password_mismatch' => ['Les deux mots de passe ne correspondent pas.', 'The two passwords do not match.'],
        'consent' => ['Acceptez la politique de données pour créer un compte.', 'Accept the data policy to create an account.'],
        'password_wrong' => ['Mot de passe incorrect.', 'Incorrect password.'],
        'link' => ['Ce lien n’est plus valable : demandez-en un nouveau.', 'This link is no longer valid: ask for a new one.'],
        'sms_limit' => ['Trop de SMS envoyés : réessayez dans une heure.', 'Too many text messages sent: try again in an hour.'],
        'sms_down' => ['Le service SMS ne répond pas : réessayez dans quelques minutes.', 'The text message service is not responding: try again in a few minutes.'],
    ];

    public function __construct(public readonly string $key)
    {
        parent::__construct(self::MESSAGES[$key][0] ?? $key, 422);
    }

    public function messageIn(string $lang): string
    {
        return self::MESSAGES[$this->key][$lang === 'en' ? 1 : 0] ?? $this->key;
    }
}
