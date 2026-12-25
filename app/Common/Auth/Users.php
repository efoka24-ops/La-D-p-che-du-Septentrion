<?php

declare(strict_types=1);

namespace App\Common\Auth;

use App\Common\Clock;
use PDO;

/** Accès aux comptes du back-office. Les règles d'attribution vivent dans RoleAssignment. */
final class Users
{
    public function __construct(private PDO $pdo, private Clock $clock)
    {
    }

    /** @return array<string, mixed>|null */
    public function row(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM users WHERE id = ?');
        $stmt->execute([$id]);

        return $stmt->fetch() ?: null;
    }

    /** @return array<string, mixed>|null */
    public function rowByEmail(string $email): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM users WHERE email = ?');
        $stmt->execute([self::normaliseEmail($email)]);

        return $stmt->fetch() ?: null;
    }

    public function current(int $id): ?CurrentUser
    {
        $row = $this->row($id);
        if ($row === null) {
            return null;
        }

        return new CurrentUser(
            (int) $row['id'],
            (string) $row['name'],
            (string) $row['email'],
            $row['phone'] !== null ? (string) $row['phone'] : null,
            (string) $row['status'],
            $this->rolesOf($id),
            $this->sectionsOf($id),
        );
    }

    /** @return list<string> */
    public function rolesOf(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT r.code FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? ORDER BY r.id');
        $stmt->execute([$id]);

        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    /** @return list<int> */
    public function sectionsOf(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT section_id FROM user_sections WHERE user_id = ? ORDER BY section_id');
        $stmt->execute([$id]);

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Comptes actifs qui portent un rôle donné. @return list<array{id:int, name:string, email:string}> */
    public function activeWithRole(string $role): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT u.id, u.name, u.email FROM users u
             JOIN user_roles ur ON ur.user_id = u.id JOIN roles r ON r.id = ur.role_id
             WHERE r.code = ? AND u.status = 'active' ORDER BY u.id"
        );
        $stmt->execute([$role]);

        return array_map(fn (array $r) => ['id' => (int) $r['id'], 'name' => $r['name'], 'email' => $r['email']], $stmt->fetchAll());
    }

    public function create(string $name, string $email, ?string $phone, string $passwordHash, string $status = 'active'): int
    {
        $now = $this->clock->stamp();
        $stmt = $this->pdo->prepare(
            'INSERT INTO users (name, email, phone, password_hash, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([trim($name), self::normaliseEmail($email), $phone, $passwordHash, $status, $now, $now]);

        return (int) $this->pdo->lastInsertId();
    }

    /** @param array<string, scalar|null> $fields */
    public function update(int $id, array $fields): void
    {
        $fields['updated_at'] = $this->clock->stamp();
        $set = implode(', ', array_map(fn (string $k) => "$k = ?", array_keys($fields)));
        $this->pdo->prepare("UPDATE users SET $set WHERE id = ?")->execute([...array_values($fields), $id]);
    }

    /**
     * Liste pour l'écran Utilisateurs et rôles.
     *
     * @return list<array{id:int, name:string, email:string, phone:?string, status:string, roles:list<string>, sections:list<int>, last_login_at:?string}>
     */
    public function all(): array
    {
        $rows = $this->pdo->query('SELECT id, name, email, phone, status, last_login_at FROM users ORDER BY name')->fetchAll();

        return array_map(fn (array $r) => [
            'id' => (int) $r['id'],
            'name' => $r['name'],
            'email' => $r['email'],
            'phone' => $r['phone'],
            'status' => $r['status'],
            'roles' => $this->rolesOf((int) $r['id']),
            'sections' => $this->sectionsOf((int) $r['id']),
            'last_login_at' => $r['last_login_at'],
        ], $rows);
    }

    public static function normaliseEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }
}
