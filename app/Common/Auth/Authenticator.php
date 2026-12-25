<?php

declare(strict_types=1);

namespace App\Common\Auth;

use App\Common\Audit\AuditLog;
use App\Common\Clock;

/**
 * Vérification du mot de passe et verrouillage (T015) : après 5 échecs, le compte est
 * verrouillé 15 minutes, même avec le bon mot de passe.
 */
final class Authenticator
{
    public const MAX_FAILURES = 5;
    public const LOCK = '+15 minutes';

    public const OK = 'ok';
    public const INVALID = 'invalid';
    public const LOCKED = 'locked';

    public function __construct(private Users $users, private Passwords $passwords, private AuditLog $audit, private Clock $clock)
    {
    }

    /** @return array{0:string, 1:?CurrentUser} */
    public function attempt(string $email, string $password, ?string $ip): array
    {
        $row = $this->users->rowByEmail($email);
        if ($row === null || $row['status'] !== 'active') {
            $this->passwords->verify($password, null);
            $this->audit->record($row ? (int) $row['id'] : null, AuditLog::CONNEXION, 'connexion.echec', ip: $ip);

            return [self::INVALID, null];
        }
        $id = (int) $row['id'];
        if ($row['locked_until'] !== null && $row['locked_until'] > $this->clock->stamp()) {
            $this->audit->record($id, AuditLog::CONNEXION, 'connexion.refusee_verrou', ip: $ip);

            return [self::LOCKED, null];
        }
        if (!$this->passwords->verify($password, $row['password_hash'])) {
            $failures = (int) $row['failed_logins'] + 1;
            $this->audit->record($id, AuditLog::CONNEXION, 'connexion.echec', ip: $ip);
            if ($failures >= self::MAX_FAILURES) {
                $this->users->update($id, ['failed_logins' => 0, 'locked_until' => $this->clock->stamp($this->clock->now()->modify(self::LOCK))]);
                $this->audit->record($id, AuditLog::CONNEXION, 'connexion.verrouillage', 'user', $id, ip: $ip);
            } else {
                $this->users->update($id, ['failed_logins' => $failures]);
            }

            return [self::INVALID, null];
        }

        $fields = ['failed_logins' => 0, 'locked_until' => null];
        if ($this->passwords->needsRehash((string) $row['password_hash'])) {
            $fields['password_hash'] = $this->passwords->hash($password);
        }
        $this->users->update($id, $fields);

        return [self::OK, $this->users->current($id)];
    }

    /** Fin de connexion (après le code SMS s'il est exigé). */
    public function complete(CurrentUser $user, ?string $ip, bool $withBackupCode = false): void
    {
        $this->users->update($user->id, ['last_login_at' => $this->clock->stamp()]);
        $this->audit->record($user->id, AuditLog::CONNEXION, $withBackupCode ? 'connexion.code_secours' : 'connexion.reussie', ip: $ip);
    }
}
