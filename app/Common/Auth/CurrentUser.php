<?php

declare(strict_types=1);

namespace App\Common\Auth;

use App\Common\Rbac\Roles;

/** Compte connecté, avec ses rôles et ses rubriques autorisées. */
final class CurrentUser
{
    /** @var list<string> */
    public readonly array $permissions;

    /**
     * @param list<string> $roles
     * @param list<int> $sectionIds
     */
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly string $email,
        public readonly ?string $phone,
        public readonly string $status,
        public readonly array $roles,
        public readonly array $sectionIds,
    ) {
        $this->permissions = Roles::permissionsOf($roles);
    }

    public function has(string $role): bool
    {
        return in_array($role, $this->roles, true);
    }

    public function can(string $permission): bool
    {
        return in_array($permission, $this->permissions, true);
    }

    public function needsSmsCode(): bool
    {
        return Roles::needsSmsCode($this->roles);
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }
}
