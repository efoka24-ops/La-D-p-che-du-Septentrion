<?php

declare(strict_types=1);

namespace App\Newsroom\Articles;

/** États d'un article (contracts/workflow.md). */
final class Status
{
    public const BROUILLON = 'brouillon';
    public const PROPOSE = 'propose';
    public const RELECTURE = 'relecture';
    public const VALIDE = 'valide';
    public const PROGRAMME = 'programme';
    public const PUBLIE = 'publie';
    public const DEPUBLIE = 'depublie';
    public const CORBEILLE = 'corbeille';
    // Reprise des contenus (US18)
    public const A_VERIFIER = 'a_verifier';
    public const VERIFIE = 'verifie';
    public const RENVOYE = 'renvoye';

    public const LABELS = [
        self::BROUILLON => 'Brouillon',
        self::PROPOSE => 'Proposé',
        self::RELECTURE => 'En relecture',
        self::VALIDE => 'Validé',
        self::PROGRAMME => 'Programmé',
        self::PUBLIE => 'Publié',
        self::DEPUBLIE => 'Dépublié',
        self::CORBEILLE => 'Corbeille',
        self::A_VERIFIER => 'À vérifier',
        self::VERIFIE => 'Vérifié',
        self::RENVOYE => 'Renvoyé',
    ];

    /** États de la reprise, gérés par l'écran Reprise et absents de la liste des articles. */
    public const REPRISE = [self::A_VERIFIER, self::VERIFIE, self::RENVOYE];

    public static function label(string $status): string
    {
        return self::LABELS[$status] ?? $status;
    }
}
