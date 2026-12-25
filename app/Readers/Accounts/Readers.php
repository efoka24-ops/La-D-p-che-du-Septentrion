<?php

declare(strict_types=1);

namespace App\Readers\Accounts;

use App\Common\Auth\Passwords;
use App\Common\Auth\Phone;
use App\Common\Auth\SmsCode;
use App\Common\Clock;
use App\Common\Mail\Mailer;
use App\Integrations\Teeeotp\OtpProvider;
use App\Integrations\Teeeotp\OtpUnavailable;
use PDO;

/**
 * Comptes lecteurs (T074, FR-022). Distincts des comptes du back-office : la session lecteur
 * utilise la clé « reader_id », jamais « user_id ». E-mail et numéro vérifiés, un numéro par compte,
 * saisies gardées en texte brut, e-mails dans la langue du lecteur.
 */
final class Readers
{
    public const NAME_MAX = 80;
    public const EMAIL_TTL = '+48 hours';
    public const RESET_TTL = '+1 hour';
    public const RESET_INTERVAL = '-10 minutes';
    public const SMS_PER_HOUR = 3;
    public const MAX_FAILURES = 5;
    public const LOCK = '+15 minutes';

    public const OK = 'ok';
    public const INVALID = 'invalid';
    public const LOCKED = 'locked';

    public function __construct(
        private PDO $pdo,
        private Clock $clock,
        private Passwords $passwords,
        private OtpProvider $otp,
        private Mailer $mailer,
        private string $appUrl,
    ) {
        $this->appUrl = rtrim($appUrl, '/');
    }

    /** Texte brut d'une ligne : balises retirées, caractères de contrôle supprimés, espaces resserrés, longueur bornée. */
    public static function plainLine(string $input, int $max): string
    {
        $text = strip_tags($input);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = strip_tags($text);
        $text = preg_replace('/[\x00-\x1F\x7F]/u', '', $text) ?? '';
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');

        return mb_substr($text, 0, $max);
    }

    /**
     * Inscription : le lecteur reçoit un lien pour son e-mail et un code SMS pour son numéro.
     *
     * @param array<string, mixed> $input
     */
    public function register(array $input, string $lang): int
    {
        $lang = $lang === 'en' ? 'en' : 'fr';
        $name = self::plainLine((string) ($input['name'] ?? ''), self::NAME_MAX);
        if ($name === '') {
            throw new ReaderRefused('name');
        }
        $email = $this->email((string) ($input['email'] ?? ''));
        $phone = Phone::normalise((string) ($input['phone'] ?? ''));
        if ($phone === null || !preg_match('/^\+237[26]\d{8}$/', $phone)) {
            throw new ReaderRefused('phone');
        }
        $this->checkPassword((string) ($input['password'] ?? ''), (string) ($input['password_confirm'] ?? ''));
        if (($input['consent'] ?? '') !== '1') {
            throw new ReaderRefused('consent');
        }
        if ($this->idBy('email', $email) !== null) {
            throw new ReaderRefused('email_taken');
        }
        if ($this->idBy('phone', $phone) !== null) {
            throw new ReaderRefused('phone_taken');
        }
        $now = $this->clock->stamp();
        $this->pdo->prepare(
            'INSERT INTO readers (email, phone, name, password_hash, lang, consent_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$email, $phone, $name, $this->passwords->hash((string) $input['password']), $lang, $now, $now, $now]);
        $id = (int) $this->pdo->lastInsertId();

        $this->sendEmailLink($id);
        try {
            $this->sendPhoneCode($id);
        } catch (ReaderRefused) {
            // Service SMS indisponible : le lecteur redemandera un code depuis la page de vérification
        }

        return $id;
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM readers WHERE id = ? AND status = 'actif'");
        $stmt->execute([$id]);

        return $stmt->fetch() ?: null;
    }

    /** @return array{0: string, 1: ?int} */
    public function authenticate(string $email, string $password): array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM readers WHERE email = ? AND status = 'actif'");
        $stmt->execute([mb_strtolower(trim($email))]);
        $row = $stmt->fetch();
        if (!$row) {
            $this->passwords->verify($password, null); // même durée de réponse

            return [self::INVALID, null];
        }
        $id = (int) $row['id'];
        if ($row['locked_until'] !== null && $row['locked_until'] > $this->clock->stamp()) {
            return [self::LOCKED, null];
        }
        if (!$this->passwords->verify($password, (string) $row['password_hash'])) {
            $failures = (int) $row['failed_logins'] + 1;
            if ($failures >= self::MAX_FAILURES) {
                $this->pdo->prepare('UPDATE readers SET failed_logins = 0, locked_until = ? WHERE id = ?')
                    ->execute([$this->clock->stamp($this->clock->now()->modify(self::LOCK)), $id]);
            } else {
                $this->pdo->prepare('UPDATE readers SET failed_logins = ? WHERE id = ?')->execute([$failures, $id]);
            }

            return [self::INVALID, null];
        }
        $hash = $this->passwords->needsRehash((string) $row['password_hash']) ? $this->passwords->hash($password) : (string) $row['password_hash'];
        $this->pdo->prepare('UPDATE readers SET failed_logins = 0, locked_until = NULL, last_login_at = ?, password_hash = ? WHERE id = ?')
            ->execute([$this->clock->stamp(), $hash, $id]);

        return [self::OK, $id];
    }

    // Vérification de l'e-mail

    public function sendEmailLink(int $id): void
    {
        $reader = $this->find($id) ?? throw new ReaderRefused('link');
        $en = $reader['lang'] === 'en';
        $token = $this->token($id, 'email', self::EMAIL_TTL);
        $url = $this->appUrl . ReaderUrls::to($reader['lang'], 'email') . '/' . $token;
        $this->mailer->send(
            (string) $reader['email'],
            $en ? 'Confirm your e-mail address – La Dépêche du Septentrion' : 'Confirmez votre adresse e-mail – La Dépêche du Septentrion',
            $en
                ? "Hello {$reader['name']},\n\nTo confirm your e-mail address, open this link within 48 hours:\n$url\n\nIf you did not create an account, ignore this message.\n\nLa Dépêche du Septentrion"
                : "Bonjour {$reader['name']},\n\nPour confirmer votre adresse e-mail, ouvrez ce lien dans les 48 heures :\n$url\n\nSi vous n’avez pas créé de compte, ignorez ce message.\n\nLa Dépêche du Septentrion"
        );
    }

    public function confirmEmail(string $token): ?int
    {
        $id = $this->useToken($token, 'email');
        if ($id !== null) {
            $this->pdo->prepare('UPDATE readers SET email_verified_at = COALESCE(email_verified_at, ?), updated_at = ? WHERE id = ?')
                ->execute([$this->clock->stamp(), $this->clock->stamp(), $id]);
        }

        return $id;
    }

    // Vérification du numéro par SMS teeeotp (5 minutes, 3 essais, 3 envois par heure)

    public function sendPhoneCode(int $id): void
    {
        $reader = $this->find($id) ?? throw new ReaderRefused('link');
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM reader_phone_codes WHERE reader_id = ? AND created_at > ?');
        $stmt->execute([$id, $this->clock->stamp($this->clock->now()->modify('-1 hour'))]);
        if ((int) $stmt->fetchColumn() >= self::SMS_PER_HOUR) {
            throw new ReaderRefused('sms_limit');
        }
        try {
            $requestId = $this->otp->send((string) $reader['phone'], 'reader_phone_' . $reader['lang']);
        } catch (OtpUnavailable) {
            throw new ReaderRefused('sms_down');
        }
        $now = $this->clock->stamp();
        $this->pdo->prepare('UPDATE reader_phone_codes SET used_at = ? WHERE reader_id = ? AND used_at IS NULL')->execute([$now, $id]);
        $this->pdo->prepare('INSERT INTO reader_phone_codes (reader_id, request_id, expires_at, attempts, created_at) VALUES (?, ?, ?, 0, ?)')
            ->execute([$id, $requestId, $this->clock->stamp($this->clock->now()->modify(SmsCode::TTL)), $now]);
    }

    /** @return string une constante de SmsCode */
    public function verifyPhone(int $id, string $code): string
    {
        $stmt = $this->pdo->prepare('SELECT * FROM reader_phone_codes WHERE reader_id = ? AND used_at IS NULL ORDER BY id DESC LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            return SmsCode::NONE;
        }
        if ($row['expires_at'] <= $this->clock->stamp()) {
            return SmsCode::EXPIRED;
        }
        if ((int) $row['attempts'] >= SmsCode::MAX_ATTEMPTS) {
            return SmsCode::TOO_MANY;
        }
        $this->pdo->prepare('UPDATE reader_phone_codes SET attempts = attempts + 1 WHERE id = ?')->execute([$row['id']]);
        $code = preg_replace('/\s+/', '', $code) ?? '';
        if (!preg_match('/^\d{6}$/', $code)) {
            return SmsCode::INVALID;
        }
        try {
            $valid = $this->otp->verify((string) $row['request_id'], $code);
        } catch (OtpUnavailable) {
            return SmsCode::UNAVAILABLE;
        }
        if (!$valid) {
            return SmsCode::INVALID;
        }
        $now = $this->clock->stamp();
        $this->pdo->prepare('UPDATE reader_phone_codes SET used_at = ? WHERE id = ?')->execute([$now, $row['id']]);
        $this->pdo->prepare('UPDATE readers SET phone_verified_at = COALESCE(phone_verified_at, ?), updated_at = ? WHERE id = ?')->execute([$now, $now, $id]);

        return SmsCode::OK;
    }

    // Mot de passe oublié : même réponse que le compte existe ou non

    public function requestReset(string $email): void
    {
        $id = $this->idBy('email', mb_strtolower(trim($email)));
        $reader = $id === null ? null : $this->find($id);
        if ($reader === null) {
            return;
        }
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM reader_tokens WHERE reader_id = ? AND purpose = 'reset' AND created_at > ?");
        $stmt->execute([$id, $this->clock->stamp($this->clock->now()->modify(self::RESET_INTERVAL))]);
        if ((int) $stmt->fetchColumn() > 0) {
            return;
        }
        $en = $reader['lang'] === 'en';
        $url = $this->appUrl . ReaderUrls::to($reader['lang'], 'forgot') . '/' . $this->token($id, 'reset', self::RESET_TTL);
        $this->mailer->send(
            (string) $reader['email'],
            $en ? 'Reset your password – La Dépêche du Septentrion' : 'Choisir un nouveau mot de passe – La Dépêche du Septentrion',
            $en
                ? "Hello {$reader['name']},\n\nTo choose a new password, open this link within one hour:\n$url\n\nIf you did not ask for it, ignore this message: your password does not change.\n\nLa Dépêche du Septentrion"
                : "Bonjour {$reader['name']},\n\nPour choisir un nouveau mot de passe, ouvrez ce lien dans l’heure :\n$url\n\nSi vous n’avez rien demandé, ignorez ce message : votre mot de passe ne change pas.\n\nLa Dépêche du Septentrion"
        );
    }

    public function resetIsValid(string $token): bool
    {
        return $this->tokenRow($token, 'reset') !== null;
    }

    public function resetPassword(string $token, string $password, string $confirm): int
    {
        if ($this->tokenRow($token, 'reset') === null) {
            throw new ReaderRefused('link');
        }
        $this->checkPassword($password, $confirm);
        $id = $this->useToken($token, 'reset') ?? throw new ReaderRefused('link');
        $this->pdo->prepare('UPDATE readers SET password_hash = ?, failed_logins = 0, locked_until = NULL, updated_at = ? WHERE id = ?')
            ->execute([$this->passwords->hash($password), $this->clock->stamp(), $id]);
        // Les autres liens de réinitialisation tombent
        $this->pdo->prepare("UPDATE reader_tokens SET used_at = ? WHERE reader_id = ? AND purpose = 'reset' AND used_at IS NULL")->execute([$this->clock->stamp(), $id]);

        return $id;
    }

    // Profil et préférences

    public function updateProfile(int $id, string $name, string $lang): void
    {
        $name = self::plainLine($name, self::NAME_MAX);
        if ($name === '') {
            throw new ReaderRefused('name');
        }
        $this->pdo->prepare('UPDATE readers SET name = ?, lang = ?, updated_at = ? WHERE id = ?')
            ->execute([$name, $lang === 'en' ? 'en' : 'fr', $this->clock->stamp(), $id]);
    }

    /** @return array<string, mixed> préférences (lettres, alertes…), vides jusqu'à US10, US11 et US12 */
    public function preferences(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT preferences FROM readers WHERE id = ?');
        $stmt->execute([$id]);
        $json = $stmt->fetchColumn();

        return is_string($json) && $json !== '' ? (array) json_decode($json, true) : [];
    }

    /** @param array<string, mixed> $preferences */
    public function setPreferences(int $id, array $preferences): void
    {
        $this->pdo->prepare('UPDATE readers SET preferences = ?, updated_at = ? WHERE id = ?')
            ->execute([json_encode($preferences, JSON_THROW_ON_ERROR), $this->clock->stamp(), $id]);
    }

    /** Suppression par le lecteur : toutes ses données personnelles sont effacées (loi n° 2024/017). */
    public function delete(int $id, string $password): void
    {
        $stmt = $this->pdo->prepare('SELECT password_hash FROM readers WHERE id = ?');
        $stmt->execute([$id]);
        if (!$this->passwords->verify($password, ($hash = $stmt->fetchColumn()) === false ? null : (string) $hash)) {
            throw new ReaderRefused('password_wrong');
        }
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('DELETE FROM reader_tokens WHERE reader_id = ?')->execute([$id]);
            $this->pdo->prepare('DELETE FROM reader_phone_codes WHERE reader_id = ?')->execute([$id]);
            // Commentaires gardés sans auteur (US10) ; signalements effacés
            $this->pdo->prepare('UPDATE comments SET reader_id = NULL WHERE reader_id = ?')->execute([$id]);
            $this->pdo->prepare('DELETE FROM comment_reports WHERE reader_id = ?')->execute([$id]);
            // Abonnements (US12) : rattachements retirés, paiements gardés sans numéro ni titulaire ;
            // l'essai reste consommé (seule l'empreinte du numéro est gardée dans trial_phones)
            $this->pdo->prepare('DELETE FROM subscription_members WHERE reader_id = ?')->execute([$id]);
            $this->pdo->prepare('UPDATE payments SET phone = NULL WHERE subscription_id IN (SELECT id FROM subscriptions WHERE reader_id = ?)')->execute([$id]);
            $this->pdo->prepare("UPDATE subscriptions SET reader_id = NULL, status = CASE WHEN status IN ('essai', 'active', 'en_grace', 'en_attente') THEN 'resiliee' ELSE status END WHERE reader_id = ?")->execute([$id]);
            $this->pdo->prepare('DELETE FROM readers WHERE id = ?')->execute([$id]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    private function email(string $input): string
    {
        $email = mb_strtolower(trim($input));
        if (mb_strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new ReaderRefused('email');
        }

        return $email;
    }

    private function checkPassword(string $password, string $confirm): void
    {
        if (mb_strlen($password) < Passwords::MIN_LENGTH) {
            throw new ReaderRefused('password_short');
        }
        if ($password !== $confirm) {
            throw new ReaderRefused('password_mismatch');
        }
    }

    private function idBy(string $column, string $value): ?int
    {
        $stmt = $this->pdo->prepare("SELECT id FROM readers WHERE $column = ?");
        $stmt->execute([$value]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    private function token(int $readerId, string $purpose, string $ttl): string
    {
        $token = bin2hex(random_bytes(32));
        $this->pdo->prepare('INSERT INTO reader_tokens (reader_id, purpose, token_hash, expires_at, created_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$readerId, $purpose, hash('sha256', $token), $this->clock->stamp($this->clock->now()->modify($ttl)), $this->clock->stamp()]);

        return $token;
    }

    /** @return array<string, mixed>|null */
    private function tokenRow(string $token, string $purpose): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT * FROM reader_tokens WHERE token_hash = ? AND purpose = ? AND used_at IS NULL AND expires_at > ?');
        $stmt->execute([hash('sha256', $token), $purpose, $this->clock->stamp()]);

        return $stmt->fetch() ?: null;
    }

    private function useToken(string $token, string $purpose): ?int
    {
        $row = $this->tokenRow($token, $purpose);
        if ($row === null) {
            return null;
        }
        $this->pdo->prepare('UPDATE reader_tokens SET used_at = ? WHERE id = ?')->execute([$this->clock->stamp(), $row['id']]);

        return (int) $row['reader_id'];
    }
}
