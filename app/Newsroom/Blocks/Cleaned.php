<?php

declare(strict_types=1);

namespace App\Newsroom\Blocks;

/** Résultat du nettoyage : blocs gardés et motifs des retraits. */
final class Cleaned
{
    /**
     * @param list<array{id: string, type: string, data: array<string, mixed>}> $blocks
     * @param list<string> $rejected
     */
    public function __construct(public readonly array $blocks, public readonly array $rejected)
    {
    }

    public function json(): string
    {
        return json_encode(['blocks' => $this->blocks], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** @return list<array{id: string, type: string, data: array<string, mixed>}> */
    public static function decode(?string $json): array
    {
        $data = $json ? json_decode($json, true) : null;

        return is_array($data['blocks'] ?? null) ? $data['blocks'] : [];
    }
}
