<?php

declare(strict_types=1);

namespace App\Common\Auth;

use App\Common\Clock;
use App\Integrations\Teeeotp\OtpProvider;
use App\Integrations\Teeeotp\OtpUnavailable;
use PDO;

/**
 * Code SMS à 6 chiffres envoyé par teeeotp : valable 5 minutes, 3 essais (T016).
 * La table login_codes ne garde que l'identifiant de demande teeeotp, jamais le code.
 */
final class SmsCode
{
    public const TTL = '+5 minutes';
    public const MAX_ATTEMPTS = 3;

    public const OK = 'ok';
    public const INVALID = 'invalid';
    public const EXPIRED = 'expired';
    public const TOO_MANY = 'too_many';
    public const NONE = 'none';
    public const UNAVAILABLE = 'unavailable';

    public function __construct(private PDO $pdo, private Clock $clock, private OtpProvider $otp)
    {
    }

    /** @throws OtpUnavailable sans numéro ou si le service SMS ne répond pas */
    public function start(CurrentUser $user): void
    {
        if ($user->phone === null || $user->phone === '') {
            throw new OtpUnavailable('Aucun numéro de téléphone sur le compte');
        }
        $requestId = $this->otp->send($user->phone, 'login');
        // Une seule demande en cours par compte
        $this->pdo->prepare('UPDATE login_codes SET used_at = ? WHERE user_id = ? AND used_at IS NULL')
            ->execute([$this->clock->stamp(), $user->id]);
        $this->pdo->prepare('INSERT INTO login_codes (user_id, request_id, expires_at, attempts, created_at) VALUES (?, ?, ?, 0, ?)')
            ->execute([$user->id, $requestId, $this->clock->stamp($this->clock->now()->modify(self::TTL)), $this->clock->stamp()]);
    }

    public function verify(int $userId, string $code): string
    {
        $stmt = $this->pdo->prepare('SELECT * FROM login_codes WHERE user_id = ? AND used_at IS NULL ORDER BY id DESC LIMIT 1');
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        if (!$row) {
            return self::NONE;
        }
        if ($row['expires_at'] <= $this->clock->stamp()) {
            return self::EXPIRED;
        }
        if ((int) $row['attempts'] >= self::MAX_ATTEMPTS) {
            return self::TOO_MANY;
        }
        $this->pdo->prepare('UPDATE login_codes SET attempts = attempts + 1 WHERE id = ?')->execute([$row['id']]);
        if (!preg_match('/^\d{6}$/', $code)) {
            return self::INVALID;
        }
        try {
            $valid = $this->otp->verify((string) $row['request_id'], $code);
        } catch (OtpUnavailable) {
            return self::UNAVAILABLE;
        }
        if (!$valid) {
            return self::INVALID;
        }
        $this->pdo->prepare('UPDATE login_codes SET used_at = ? WHERE id = ?')->execute([$this->clock->stamp(), $row['id']]);

        return self::OK;
    }
}
