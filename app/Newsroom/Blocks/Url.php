<?php

declare(strict_types=1);

namespace App\Newsroom\Blocks;

/** Découpage prudent d'une adresse collée par la rédaction. */
final class Url
{
    /**
     * @return array{0: string, 1: string, 2: array<string, mixed>, 3: string}|null hôte sans « www. » ni « m. », chemin, paramètres, fragment
     */
    public static function parts(string $raw): ?array
    {
        $raw = trim($raw);
        // Caractères permis dans une adresse (RFC 3986) : rien qui puisse sortir d'un attribut
        if ($raw === '' || strlen($raw) > 500 || !preg_match('#^https?://[A-Za-z0-9\-._~:/?\#\[\]@!$&\'()*+,;=%]+$#', $raw)) {
            return null;
        }
        $parts = parse_url($raw);
        if (!is_array($parts) || !isset($parts['host']) || isset($parts['user']) || isset($parts['port'])) {
            return null;
        }
        $host = strtolower($parts['host']);
        $host = preg_replace('/^(?:www|m|web)\./', '', $host) ?? $host;
        parse_str($parts['query'] ?? '', $query);

        return [$host, $parts['path'] ?? '/', $query, $parts['fragment'] ?? ''];
    }
}
