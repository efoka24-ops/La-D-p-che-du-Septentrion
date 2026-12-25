<?php

declare(strict_types=1);

namespace App\Common\Auth;

/** Mots de passe en Argon2id (plan, point 8). */
final class Passwords
{
    public const MIN_LENGTH = 12;

    /** Hash factice pour garder un temps de réponse égal quand l'e-mail n'existe pas. */
    private ?string $dummy = null;

    /** @param array{memory_cost?:int, time_cost?:int, threads?:int} $options */
    public function __construct(private array $options = [])
    {
    }

    public function hash(string $password): string
    {
        return password_hash($password, PASSWORD_ARGON2ID, $this->options);
    }

    public function verify(string $password, ?string $hash): bool
    {
        if ($hash === null || $hash === '') {
            password_verify($password, $this->dummy ??= $this->hash(bin2hex(random_bytes(8))));

            return false;
        }

        return password_verify($password, $hash);
    }

    public function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, PASSWORD_ARGON2ID, $this->options);
    }

    /** @return string|null message d'erreur, ou null si le mot de passe convient */
    public function weakness(string $password, string $confirm): ?string
    {
        if (mb_strlen($password) < self::MIN_LENGTH) {
            return 'Le mot de passe doit compter au moins ' . self::MIN_LENGTH . ' caractères.';
        }
        if ($password !== $confirm) {
            return 'Les deux mots de passe ne correspondent pas.';
        }

        return null;
    }
}
