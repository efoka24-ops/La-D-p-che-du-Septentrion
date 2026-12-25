<?php

declare(strict_types=1);

namespace App\Public\Metrics;

/**
 * Point d'arrivée de la balise de mesure (public/m.php) : une ligne par événement dans un fichier
 * horaire, sans base de données, sans session ni cookie, sans adresse IP ni navigateur (FR-015).
 * Ligne : horodatage, article, événement (v lecture, c lecture complète), source, mobile (0 ou 1).
 * Publicité (US13) : p=<campagne>&e=i (affichage) ou k (clic), dans pub-AAAAMMJJHH.log : horodatage, campagne, événement.
 */
final class Beacon
{
    public const SOURCES = ['direct', 'search', 'social', 'newsletter', 'other'];
    private const BOTS = '/bot|crawl|spider|slurp|preview|facebookexternalhit|headless|lighthouse/i';

    public function __construct(private string $dir)
    {
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, string> en-têtes de la réponse (204)
     */
    public function handle(array $query, string $userAgent, ?int $now = null): array
    {
        $headers = ['Cache-Control' => 'no-store', 'Content-Type' => 'text/plain'];
        if (isset($query['p'])) {
            $this->ad($query, $userAgent, $now ?? time());

            return $headers;
        }
        $article = (string) ($query['a'] ?? '');
        $event = (string) ($query['e'] ?? '');
        if (!preg_match('/^[1-9][0-9]{0,9}$/', $article) || !in_array($event, ['v', 'c'], true) || preg_match(self::BOTS, $userAgent)) {
            return $headers;
        }
        $source = (string) ($query['s'] ?? 'direct');
        $source = in_array($source, self::SOURCES, true) ? $source : 'other';
        $mobile = preg_match('/Mobi|Android|iPhone|iPad/i', $userAgent) ? 1 : 0;
        $now ??= time();
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0775, true);
        }
        @file_put_contents($this->dir . '/' . gmdate('YmdH', $now) . '.log', "$now\t$article\t$event\t$source\t$mobile\n", FILE_APPEND | LOCK_EX);

        return $headers;
    }

    /** @param array<string, mixed> $query */
    private function ad(array $query, string $userAgent, int $now): void
    {
        $campaign = (string) $query['p'];
        $event = (string) ($query['e'] ?? '');
        if (!preg_match('/^[1-9][0-9]{0,9}$/', $campaign) || !in_array($event, ['i', 'k'], true) || preg_match(self::BOTS, $userAgent)) {
            return;
        }
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0775, true);
        }
        @file_put_contents($this->dir . '/pub-' . gmdate('YmdH', $now) . '.log', "$now\t$campaign\t$event\n", FILE_APPEND | LOCK_EX);
    }
}
