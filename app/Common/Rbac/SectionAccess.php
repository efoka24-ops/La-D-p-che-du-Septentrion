<?php

declare(strict_types=1);

namespace App\Common\Rbac;

use App\Common\Auth\CurrentUser;

/**
 * Rubriques autorisées (FR-020). Journalistes et contributeurs n'ont accès qu'aux rubriques
 * qui leur sont attribuées (aucune ligne = aucune) ; les autres rôles éditoriaux les ont toutes ;
 * l'administrateur et le commercial n'en ont aucune.
 */
final class SectionAccess
{
    public function allows(CurrentUser $user, int $sectionId): bool
    {
        if (!$user->can('editorial.read')) {
            return false;
        }
        if ($this->seesAll($user)) {
            return true;
        }

        return in_array($sectionId, $user->sectionIds, true);
    }

    public function seesAll(CurrentUser $user): bool
    {
        return $user->can('editorial.read')
            && array_diff(array_intersect($user->roles, Roles::NEWSROOM), Roles::SECTION_LIMITED) !== [];
    }
}
