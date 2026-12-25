<?php

declare(strict_types=1);

namespace App\Newsroom\Blocks;

/**
 * Nettoie le JSON envoyé par l'éditeur (Editor.js) avant tout enregistrement (T024).
 * Le serveur fait foi : un bloc inconnu, un lien d'un autre service ou un texte vide est retiré,
 * et chaque retrait est signalé à la rédaction.
 */
final class BlockCleaner
{
    public const MAX_BLOCKS = 600;
    private const LIST_DEPTH = 3;

    public function __construct(private HtmlCleaner $html)
    {
    }

    /** @param mixed $data JSON d'Editor.js (chaîne ou tableau décodé) */
    public function clean(mixed $data): Cleaned
    {
        if (is_string($data)) {
            $data = $data === '' ? [] : json_decode($data, true);
        }
        $raw = is_array($data) ? ($data['blocks'] ?? $data) : [];
        $blocks = [];
        $rejected = [];
        $ids = [];

        foreach (is_array($raw) ? array_slice(array_values($raw), 0, self::MAX_BLOCKS) : [] as $block) {
            if (!is_array($block) || !is_string($block['type'] ?? null) || !is_array($block['data'] ?? null)) {
                continue;
            }
            $type = $block['type'];
            $d = $block['data'];
            $clean = match ($type) {
                'paragraph' => $this->filled(['text' => $this->html->inline($this->str($d, 'text'))], 'text'),
                'header' => $this->filled([
                    'text' => $this->html->inline($this->str($d, 'text')),
                    'level' => max(2, min(4, (int) ($d['level'] ?? 2))),
                ], 'text'),
                'quote' => $this->filled([
                    'text' => $this->html->inline($this->str($d, 'text')),
                    'caption' => $this->html->text($this->str($d, 'caption')),
                ], 'text'),
                'list' => $this->list($d),
                'box' => $this->filled([
                    'title' => $this->html->text($this->str($d, 'title')),
                    'text' => $this->html->inline($this->str($d, 'text')),
                ], 'text'),
                'embed' => $this->embed($d, $rejected),
                'map' => $this->map($d, $rejected),
                'image' => ($id = (int) ($d['media_id'] ?? 0)) > 0
                    ? ['media_id' => $id, 'caption' => $this->html->text($this->str($d, 'caption'))]
                    : null,
                'related' => ($id = (int) ($d['article_id'] ?? 0)) > 0 ? ['article_id' => $id] : null,
                default => $this->unknown($type, $rejected),
            };
            if ($clean === null) {
                continue;
            }
            $id = $this->id($block['id'] ?? null, $ids);
            $ids[$id] = true;
            $blocks[] = ['id' => $id, 'type' => $type, 'data' => $clean];
        }

        return new Cleaned($blocks, $rejected);
    }

    /** @param array<string, mixed> $d */
    private function str(array $d, string $key): string
    {
        return is_scalar($d[$key] ?? null) ? (string) $d[$key] : '';
    }

    /** @param array<string, mixed> $data */
    private function filled(array $data, string $key): ?array
    {
        return trim(strip_tags(str_replace('<br>', ' ', (string) $data[$key]))) === '' ? null : $data;
    }

    /** @param array<string, mixed> $d */
    private function list(array $d): ?array
    {
        $items = $this->items($d['items'] ?? [], 1);

        return $items === [] ? null : ['style' => ($d['style'] ?? '') === 'ordered' ? 'ordered' : 'unordered', 'items' => $items];
    }

    /** @return list<array{content: string, items: list<mixed>}> */
    private function items(mixed $items, int $depth): array
    {
        $out = [];
        foreach (is_array($items) ? array_slice($items, 0, 200) : [] as $item) {
            $content = is_string($item) ? $item : (is_array($item) && is_scalar($item['content'] ?? null) ? (string) $item['content'] : '');
            $content = $this->html->inline($content);
            $children = $depth < self::LIST_DEPTH && is_array($item) ? $this->items($item['items'] ?? [], $depth + 1) : [];
            if (trim(strip_tags($content)) !== '' || $children !== []) {
                $out[] = ['content' => $content, 'items' => $children];
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $d
     * @param list<string> $rejected
     */
    private function embed(array $d, array &$rejected): ?array
    {
        $url = $this->str($d, 'url') ?: $this->str($d, 'source');
        $embed = EmbedUrl::parse($url);
        if ($embed === null) {
            $rejected[] = 'Lien vidéo ou son refusé (' . mb_substr($url, 0, 80) . ') : seuls YouTube, Facebook ou SoundCloud sont acceptés.';

            return null;
        }

        return ['service' => $embed->service, 'url' => $embed->url, 'caption' => $this->html->text($this->str($d, 'caption'))];
    }

    /**
     * @param array<string, mixed> $d
     * @param list<string> $rejected
     */
    private function map(array $d, array &$rejected): ?array
    {
        $url = $this->str($d, 'url');
        $map = MapUrl::parse($url);
        if ($map === null) {
            $rejected[] = 'Carte refusée (' . mb_substr($url, 0, 80) . ') : seul un lien OpenStreetMap est accepté.';

            return null;
        }

        return $map->toData() + ['caption' => $this->html->text($this->str($d, 'caption'))];
    }

    /** @param list<string> $rejected */
    private function unknown(string $type, array &$rejected): ?array
    {
        $rejected[] = 'Bloc « ' . mb_substr(preg_replace('/[^A-Za-z0-9_-]/', '', $type) ?? '', 0, 30) . ' » non pris en charge : retiré.';

        return null;
    }

    /** @param array<string, true> $taken */
    private function id(mixed $raw, array $taken): string
    {
        $id = is_string($raw) ? substr(preg_replace('/[^A-Za-z0-9_-]/', '', $raw) ?? '', 0, 40) : '';
        while ($id === '' || isset($taken[$id])) {
            $id = substr(bin2hex(random_bytes(6)), 0, 10);
        }

        return $id;
    }
}
