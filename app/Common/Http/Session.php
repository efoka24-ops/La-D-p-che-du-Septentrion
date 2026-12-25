<?php

declare(strict_types=1);

namespace App\Common\Http;

/**
 * Session de l'utilisateur. En production elle s'appuie sur la session PHP (cookie
 * HttpOnly, SameSite=Lax, Secure en HTTPS) ; en test, sur un simple tableau.
 *
 * La session PHP n'est ouverte qu'au besoin : une simple lecture sans cookie ne crée rien,
 * pour que les pages publiques restent sans cookie et puissent être mises en cache.
 */
class Session
{
    public const COOKIE = 'dds_session';

    /** @var array<string, mixed> */
    private array $memory = [];

    public function __construct(private bool $native = false, private bool $secure = false)
    {
    }

    public static function native(bool $secure): self
    {
        return new self(true, $secure);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        if (!$this->native) {
            return $this->memory[$key] ?? $default;
        }
        if (!$this->start(false)) {
            return $default;
        }

        return $_SESSION[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        if ($this->native) {
            $this->start(true);
            $_SESSION[$key] = $value;
        } else {
            $this->memory[$key] = $value;
        }
    }

    public function remove(string $key): void
    {
        if (!$this->native) {
            unset($this->memory[$key]);
        } elseif ($this->start(false)) {
            unset($_SESSION[$key]);
        }
    }

    /** Nouvel identifiant de session après connexion, contre la fixation de session. */
    public function regenerate(): void
    {
        if ($this->native && $this->start(true)) {
            session_regenerate_id(true);
        }
    }

    public function clear(): void
    {
        if (!$this->native) {
            $this->memory = [];
        } elseif ($this->start(false)) {
            $_SESSION = [];
        }
    }

    /** Jeton anti-CSRF des formulaires. */
    public function csrfToken(): string
    {
        $token = $this->get('_csrf');
        if (!is_string($token) || strlen($token) !== 64) {
            $token = bin2hex(random_bytes(32));
            $this->set('_csrf', $token);
        }

        return $token;
    }

    /** Message affiché une seule fois. */
    public function flash(string $message, string $kind = 'info'): void
    {
        $messages = $this->get('_flash', []);
        $messages[] = ['kind' => $kind, 'message' => $message];
        $this->set('_flash', $messages);
    }

    /** @return list<array{kind:string, message:string}> */
    public function takeFlash(): array
    {
        $messages = $this->get('_flash', []);
        if ($messages !== []) {
            $this->remove('_flash');
        }

        return is_array($messages) ? $messages : [];
    }

    private function start(bool $create): bool
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return true;
        }
        if (!$create && !isset($_COOKIE[self::COOKIE])) {
            return false;
        }
        if (headers_sent()) {
            return false;
        }
        session_name(self::COOKIE);
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $this->secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');

        return session_start();
    }
}
