<?php

declare(strict_types=1);

namespace App\Import;

/** Format d'échange de la reprise : un objet JSON par ligne (docs/reprise-format.md). */
final class JsonLinesReader implements SourceReader
{
    public function items(string $path): \Generator
    {
        $handle = @fopen($path, 'r');
        if ($handle === false) {
            throw new \RuntimeException('Fichier de reprise illisible.');
        }
        try {
            $line = 0;
            $position = 0;
            while (($raw = fgets($handle)) !== false) {
                $line++;
                $raw = trim($raw);
                if ($raw === '') {
                    continue;
                }
                $data = json_decode($raw, true);
                yield $position++ => is_array($data) ? $this->item($data, $line) : "Ligne $line : JSON illisible.";
            }
        } finally {
            fclose($handle);
        }
    }

    /** @param array<string, mixed> $d */
    private function item(array $d, int $line): SourceItem|string
    {
        $id = trim((string) ($d['id'] ?? ''));
        if ($id === '' || !is_scalar($d['id'])) {
            return "Ligne $line : identifiant d’origine (id) manquant.";
        }
        $str = fn (string $key) => is_scalar($d[$key] ?? null) ? trim((string) $d[$key]) : '';
        $en = is_array($d['en'] ?? null) && trim((string) ($d['en']['title'] ?? '')) !== ''
            ? ['title' => (string) $d['en']['title'], 'lede' => (string) ($d['en']['lede'] ?? ''), 'html' => (string) ($d['en']['html'] ?? '')]
            : null;

        return new SourceItem(
            id: mb_substr($id, 0, 190),
            title: $str('title'),
            html: $str('html'),
            date: SourceItem::utc($str('date')),
            lede: $str('lede'),
            url: $str('url') ?: null,
            author: $str('author'),
            section: $str('section'),
            tags: array_values(array_filter(array_map(fn ($t) => is_scalar($t) ? trim((string) $t) : '', is_array($d['tags'] ?? null) ? $d['tags'] : []))),
            image: $str('image') ?: null,
            imageCaption: $str('image_caption'),
            imageCredit: $str('image_credit'),
            paid: filter_var($d['paid'] ?? false, FILTER_VALIDATE_BOOLEAN),
            en: $en,
        );
    }
}
