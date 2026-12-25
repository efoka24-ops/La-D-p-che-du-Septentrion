<?php

declare(strict_types=1);

namespace App\Common\Auth;

use App\Common\Clock;
use PDO;

/**
 * 10 codes de secours à usage unique, remis à l'activation d'un compte à code SMS (T016).
 * Format « abcd-2345 » (sans caractères ambigus). Stockés en HMAC-SHA256 avec APP_KEY.
 */
final class BackupCodes
{
    public const COUNT = 10;
    private const ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

    public function __construct(private PDO $pdo, private Clock $clock, private string $key)
    {
    }

    /** Remplace les codes existants. @return list<string> codes en clair, à afficher une seule fois */
    public function generate(int $userId): array
    {
        $this->pdo->prepare('DELETE FROM backup_codes WHERE user_id = ?')->execute([$userId]);
        $insert = $this->pdo->prepare('INSERT INTO backup_codes (user_id, code_hash, created_at) VALUES (?, ?, ?)');
        $codes = [];
        while (count($codes) < self::COUNT) {
            $code = $this->randomBlock() . '-' . $this->randomBlock();
            if (in_array($code, $codes, true)) {
                continue;
            }
            $codes[] = $code;
            $insert->execute([$userId, $this->hash($code), $this->clock->stamp()]);
        }

        return $codes;
    }

    /** Consomme le code s'il est valide et jamais utilisé. */
    public function use(int $userId, string $input): bool
    {
        $code = self::normalise($input);
        if (!preg_match('/^[a-z2-9]{4}-[a-z2-9]{4}$/', $code)) {
            return false;
        }
        $stmt = $this->pdo->prepare('UPDATE backup_codes SET used_at = ? WHERE user_id = ? AND code_hash = ? AND used_at IS NULL');
        $stmt->execute([$this->clock->stamp(), $userId, $this->hash($code)]);

        return $stmt->rowCount() === 1;
    }

    public function remaining(int $userId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM backup_codes WHERE user_id = ? AND used_at IS NULL');
        $stmt->execute([$userId]);

        return (int) $stmt->fetchColumn();
    }

    public static function looksLikeBackupCode(string $input): bool
    {
        return (bool) preg_match('/^[a-z2-9]{4}-?[a-z2-9]{4}$/', self::normalise($input, false));
    }

    private static function normalise(string $input, bool $withDash = true): string
    {
        $code = strtolower(preg_replace('/[\s]/', '', $input) ?? '');
        if ($withDash && preg_match('/^[a-z2-9]{8}$/', $code)) {
            $code = substr($code, 0, 4) . '-' . substr($code, 4);
        }

        return $code;
    }

    private function randomBlock(): string
    {
        $block = '';
        for ($i = 0; $i < 4; $i++) {
            $block .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $block;
    }

    private function hash(string $code): string
    {
        if (strlen($this->key) < 32) {
            throw new \RuntimeException('APP_KEY manquante ou trop courte (64 caractères hexadécimaux attendus)');
        }

        return hash_hmac('sha256', $code, $this->key);
    }
}
