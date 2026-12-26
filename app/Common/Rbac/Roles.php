<?php

declare(strict_types=1);

namespace App\Common\Rbac;

/**
 * Les 8 rôles du back-office et leurs droits (T017). Une seule table, lue par les routes,
 * les gabarits (menu) et RoleAssignment.
 */
final class Roles
{
    public const DP = 'directeur_publication';
    public const RC = 'redacteur_en_chef';
    public const SR = 'secretaire_redaction';
    public const JOURNALISTE = 'journaliste';
    public const CONTRIBUTEUR = 'contributeur';
    public const MODERATEUR = 'moderateur';
    public const ADMIN = 'administrateur';
    public const COMMERCIAL = 'commercial';

    /** Ordre d'affichage. */
    public const ALL = [self::DP, self::RC, self::SR, self::JOURNALISTE, self::CONTRIBUTEUR, self::MODERATEUR, self::ADMIN, self::COMMERCIAL];
    public const NEWSROOM = [self::DP, self::RC, self::SR, self::JOURNALISTE, self::CONTRIBUTEUR, self::MODERATEUR];
    public const OUTSIDE_NEWSROOM = [self::ADMIN, self::COMMERCIAL];

    /** Code SMS à chaque connexion (US6, scénario 1). */
    public const SMS_CODE = [self::ADMIN, self::DP, self::RC, self::SR, self::COMMERCIAL];

    /** Rôles limités à leurs rubriques autorisées (FR-020). */
    public const SECTION_LIMITED = [self::JOURNALISTE, self::CONTRIBUTEUR];

    public const LABELS = [
        self::DP => 'Directeur de la publication',
        self::RC => 'Rédacteur en chef',
        self::SR => 'Secrétaire de rédaction',
        self::JOURNALISTE => 'Journaliste',
        self::CONTRIBUTEUR => 'Contributeur',
        self::MODERATEUR => 'Modérateur',
        self::ADMIN => 'Administrateur',
        self::COMMERCIAL => 'Commercial',
    ];

    /**
     * Droits par rôle. Le directeur de la publication voit tout et peut dépublier,
     * sans écrire ni publier (FR-026) ; l'administrateur et le commercial n'ont aucun droit éditorial.
     */
    /*
     * editorial.review  : relire, renvoyer, valider, marquer une langue « relue », corriger un publié
     * editorial.publish : programmer et publier un article (rédacteur en chef seul, FR-003)
     * editorial.unpublish : dépublier un article (rédacteur en chef, directeur de la publication)
     * briefs.publish    : publier ou dépublier une brève (secrétariat, rédacteur en chef, FR-017)
     * media.manage      : médiathèque (permission « photo » des journalistes)
     * live.write        : écrire, corriger, épingler les entrées d'un direct (US14) ; live.manage : ouvrir et clore
     * replies.manage    : registre des droits de réponse (rédacteur en chef, directeur de la publication, US9)
     */
    private const PERMISSIONS = [
        self::DP => ['editorial.read', 'editorial.unpublish', 'comments.read', 'prices.validate', 'reprise.follow', 'users.manage', 'audit.read', 'monetisation.read', 'replies.manage', 'audience.read'],
        self::RC => ['editorial.read', 'editorial.write', 'editorial.review', 'editorial.publish', 'editorial.unpublish', 'briefs.publish', 'editorial.frontpage', 'sections.manage', 'media.manage', 'comments.moderate', 'comments.read', 'reprise.follow', 'reprise.verify', 'reprise.manage', 'users.manage', 'audit.read', 'replies.manage', 'newsletters.compose', 'audience.read', 'live.write', 'live.manage'],
        self::SR => ['editorial.read', 'editorial.write', 'editorial.review', 'briefs.publish', 'media.manage', 'comments.moderate', 'comments.read', 'reprise.verify', 'newsletters.compose', 'audience.read', 'live.write', 'live.manage'],
        self::JOURNALISTE => ['editorial.read', 'editorial.write', 'media.manage', 'audience.read', 'live.write'],
        self::CONTRIBUTEUR => ['editorial.read', 'editorial.write'],
        self::MODERATEUR => ['editorial.read', 'comments.moderate', 'comments.read'],
        self::ADMIN => ['users.manage', 'audit.read', 'settings.manage'],
        self::COMMERCIAL => ['monetisation.read', 'monetisation.manage', 'audit.read'],
    ];

    /**
     * @param list<string> $roles
     * @return list<string>
     */
    public static function permissionsOf(array $roles): array
    {
        $permissions = [];
        foreach ($roles as $role) {
            $permissions = [...$permissions, ...(self::PERMISSIONS[$role] ?? [])];
        }

        return array_values(array_unique($permissions));
    }

    /**
     * Code SMS à la connexion (FR-006). Décision du porteur du 2026-12-26 : connexion par e-mail et mot de
     * passe seulement ; le code SMS revient avec LOGIN_SMS_CODE=1 (réglé au démarrage par le Kernel).
     */
    public static bool $smsLogin = true;

    /** @param list<string> $roles */
    public static function needsSmsCode(array $roles): bool
    {
        return self::$smsLogin && array_intersect($roles, self::SMS_CODE) !== [];
    }

    /** @param list<string> $roles */
    public static function isNewsroom(array $roles): bool
    {
        return array_intersect($roles, self::NEWSROOM) !== [];
    }

    /** Page d'arrivée du back-office (US6, scénario 14). @param list<string> $roles */
    public static function landing(array $roles): ?string
    {
        if (self::isNewsroom($roles)) {
            return '/redaction/tableau-de-bord';
        }
        if (in_array(self::COMMERCIAL, $roles, true)) {
            return '/redaction/monetisation';
        }
        if (in_array(self::ADMIN, $roles, true)) {
            return '/redaction/utilisateurs';
        }

        return null;
    }

    /** @param list<string> $roles */
    public static function sort(array $roles): array
    {
        return array_values(array_intersect(self::ALL, $roles));
    }
}
