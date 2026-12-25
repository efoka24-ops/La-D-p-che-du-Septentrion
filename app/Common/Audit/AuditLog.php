<?php

declare(strict_types=1);

namespace App\Common\Audit;

use App\Common\Auth\CurrentUser;
use App\Common\Clock;
use PDO;

/**
 * Journal d'audit en ajout seul (T018) : il n'y a ni modification ni suppression.
 * On n'y écrit que les noms des champs modifiés, jamais leur contenu ni le corps d'un texte.
 */
final class AuditLog
{
    public const EDITORIAL = 'editorial';
    public const ADMINISTRATION = 'administration';
    public const CONNEXION = 'connexion';
    public const ABONNEMENT = 'abonnement';
    public const DOMAINS = [self::EDITORIAL, self::ADMINISTRATION, self::CONNEXION, self::ABONNEMENT];

    /** Domaines visibles selon le rôle (US6, scénario 9). */
    private const VISIBLE = [
        'directeur_publication' => self::DOMAINS,
        'redacteur_en_chef' => [self::EDITORIAL],
        'administrateur' => [self::ADMINISTRATION, self::CONNEXION],
        'commercial' => [self::ABONNEMENT],
    ];

    public function __construct(private PDO $pdo, private Clock $clock)
    {
    }

    /** @param list<string> $fields noms des champs touchés */
    public function record(
        ?int $userId,
        string $domain,
        string $action,
        ?string $entityType = null,
        int|string|null $entityId = null,
        array $fields = [],
        ?string $ip = null,
    ): void {
        if (!in_array($domain, self::DOMAINS, true)) {
            throw new \InvalidArgumentException("Domaine d'audit inconnu : $domain");
        }
        foreach ($fields as $field) {
            if (!is_string($field) || !preg_match('/^[a-z_\.]{1,40}$/', $field)) {
                throw new \InvalidArgumentException("Le journal n'accepte que des noms de champs");
            }
        }
        $this->pdo->prepare(
            'INSERT INTO audit_logs (user_id, domain, action, entity_type, entity_id, fields, ip, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $userId,
            $domain,
            $action,
            $entityType,
            $entityId === null ? null : (string) $entityId,
            $fields === [] ? null : json_encode(array_values($fields)),
            $ip,
            $this->clock->stamp(),
        ]);
    }

    /** @return list<string> */
    public static function domainsFor(CurrentUser $user): array
    {
        $domains = [];
        foreach ($user->roles as $role) {
            $domains = [...$domains, ...(self::VISIBLE[$role] ?? [])];
        }

        return array_values(array_intersect(self::DOMAINS, $domains));
    }

    /** @return list<array<string, mixed>> lignes visibles, les plus récentes d'abord */
    public function visibleTo(CurrentUser $user, ?string $domain = null, int $limit = 200): array
    {
        $domains = self::domainsFor($user);
        if ($domain !== null) {
            $domains = array_values(array_intersect($domains, [$domain]));
        }
        if ($domains === []) {
            return [];
        }
        $marks = implode(', ', array_fill(0, count($domains), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT a.*, u.name AS user_name FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id
             WHERE a.domain IN ($marks) ORDER BY a.id DESC LIMIT " . max(1, min($limit, 1000))
        );
        $stmt->execute($domains);

        return $stmt->fetchAll();
    }
}
