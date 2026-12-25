<?php

declare(strict_types=1);

namespace App\Common;

/**
 * Réglages lus dans un fichier .env simple (CLE=valeur), sans dépendance externe.
 * Les variables d'environnement du processus priment sur le fichier.
 */
final class Config
{
    /** @param array<string, string> $values */
    /** Variables d'environnement reprises même sans entrée dans .env. */
    private const ENV_KEYS = '/^(APP|DB|FEATURES|TEEEOTP|INSTALL|DEPLOY|MAIL|APISUNGKU)_/';

    public function __construct(private array $values = [])
    {
    }

    public static function fromFile(string $path): self
    {
        $values = [];
        if (is_file($path)) {
            foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                    continue;
                }
                [$key, $value] = explode('=', $line, 2);
                $value = trim($value);
                if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[-1] === $value[0]) {
                    $value = substr($value, 1, -1);
                }
                $values[trim($key)] = $value;
            }
        }
        // Les variables d'environnement l'emportent (CI, serveur sans .env).
        foreach (getenv() as $key => $env) {
            if (array_key_exists($key, $values) || preg_match(self::ENV_KEYS, (string) $key)) {
                $values[$key] = $env;
            }
        }

        return new self($values);
    }

    public function get(string $key, string $default = ''): string
    {
        return $this->values[$key] ?? $default;
    }

    public function bool(string $key, bool $default = false): bool
    {
        if (!isset($this->values[$key])) {
            return $default;
        }

        return in_array(strtolower($this->values[$key]), ['1', 'true', 'yes', 'on', 'oui'], true);
    }

    public function int(string $key, int $default = 0): int
    {
        return isset($this->values[$key]) && is_numeric($this->values[$key]) ? (int) $this->values[$key] : $default;
    }

    /** @param array<string, string> $overrides */
    public function with(array $overrides): self
    {
        return new self(array_merge($this->values, $overrides));
    }
}
