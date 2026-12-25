<?php

declare(strict_types=1);

namespace App\Newsroom\Blocks;

/**
 * Rendu serveur des blocs en HTML (T024), utilisé par le site public et l'aperçu.
 * Les champs enrichis ont été nettoyés à l'enregistrement ; les champs texte sont échappés ici.
 * Vidéos, sons et cartes : un simple lien, transformé en lecteur au clic (3G, constitution IV).
 */
final class BlockRenderer
{
    private const LABELS = [
        'fr' => ['youtube' => 'Voir la vidéo sur YouTube', 'facebook' => 'Voir la vidéo sur Facebook', 'soundcloud' => 'Écouter sur SoundCloud', 'map' => 'Voir la carte', 'photo' => 'Photo : ', 'related' => 'À lire aussi'],
        'en' => ['youtube' => 'Watch on YouTube', 'facebook' => 'Watch on Facebook', 'soundcloud' => 'Listen on SoundCloud', 'map' => 'View the map', 'photo' => 'Photo: ', 'related' => 'Read also'],
    ];

    /** @param list<array{id: string, type: string, data: array<string, mixed>}> $blocks */
    public function render(array $blocks, BlockContext $context): string
    {
        $labels = self::LABELS[$context->lang()] ?? self::LABELS['fr'];
        $html = '';
        foreach ($blocks as $block) {
            $d = $block['data'];
            $html .= match ($block['type']) {
                'paragraph' => '<p>' . $d['text'] . '</p>',
                'header' => sprintf('<h%1$d id="p-%2$s">%3$s</h%1$d>', (int) $d['level'], self::e($block['id']), $d['text']),
                'quote' => '<blockquote class="quote"><p>' . $d['text'] . '</p>'
                    . (($d['caption'] ?? '') !== '' ? '<footer>' . self::e($d['caption']) . '</footer>' : '') . '</blockquote>',
                'list' => $this->list($d['items'], $d['style'] === 'ordered' ? 'ol' : 'ul'),
                'box' => '<aside class="box">' . (($d['title'] ?? '') !== '' ? '<h3>' . self::e($d['title']) . '</h3>' : '')
                    . '<p>' . $d['text'] . '</p></aside>',
                'embed' => $this->embed($d, $labels),
                'map' => $this->map($d, $labels),
                'image' => $this->image($d, $context, $labels),
                'related' => $this->related($d, $context, $labels),
                default => '',
            };
        }

        return $html;
    }

    /** Texte brut des blocs, pour la recherche, le temps de lecture et l'édition PDF. */
    public function plainText(array $blocks): string
    {
        $lines = [];
        $text = fn (string $s) => trim(html_entity_decode(strip_tags(str_replace('<br>', ' ', $s)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $walk = function (array $items) use (&$walk, &$lines, $text): void {
            foreach ($items as $item) {
                $lines[] = $text($item['content']);
                $walk($item['items'] ?? []);
            }
        };
        foreach ($blocks as $block) {
            $d = $block['data'];
            match ($block['type']) {
                'paragraph', 'header' => $lines[] = $text($d['text']),
                'quote' => array_push($lines, $text($d['text']), $text($d['caption'] ?? '')),
                'box' => array_push($lines, $text($d['title'] ?? ''), $text($d['text'])),
                'list' => $walk($d['items']),
                default => null,
            };
        }

        return implode("\n", array_values(array_filter($lines, fn ($l) => $l !== '')));
    }

    /** Minutes de lecture, à 220 mots par minute. */
    public function readingMinutes(array $blocks): int
    {
        $words = count(preg_split('/\s+/u', $this->plainText($blocks), -1, PREG_SPLIT_NO_EMPTY) ?: []);

        return max(1, (int) ceil($words / 220));
    }

    private function list(array $items, string $tag): string
    {
        $html = "<$tag>";
        foreach ($items as $item) {
            $html .= '<li>' . $item['content'] . (($item['items'] ?? []) !== [] ? $this->list($item['items'], $tag) : '') . '</li>';
        }

        return $html . "</$tag>";
    }

    /** @param array<string, string> $labels */
    private function embed(array $d, array $labels): string
    {
        $embed = EmbedUrl::parse((string) $d['url']);
        if ($embed === null) {
            return '';
        }

        return $this->facade('embed embed--' . $embed->service, $embed->url, $embed->embed, $labels[$embed->service], (string) ($d['caption'] ?? ''));
    }

    /** @param array<string, string> $labels */
    private function map(array $d, array $labels): string
    {
        $map = MapUrl::fromData($d);

        return $this->facade('embed embed--map', $map->url(), $map->embed(), $labels['map'], (string) ($d['caption'] ?? ''));
    }

    private function facade(string $class, string $href, string $embed, string $label, string $caption): string
    {
        return '<figure class="' . $class . '"><a class="embed__link" href="' . self::e($href) . '" data-embed="' . self::e($embed)
            . '" target="_blank" rel="noopener noreferrer">' . self::e($label) . '</a>'
            . ($caption !== '' ? '<figcaption>' . self::e($caption) . '</figcaption>' : '') . '</figure>';
    }

    /** @param array<string, string> $labels */
    private function image(array $d, BlockContext $context, array $labels): string
    {
        $media = $context->media((int) $d['media_id']);
        if ($media === null) {
            return '';
        }
        $caption = ($d['caption'] ?? '') !== '' ? $d['caption'] : $media['caption'];

        return '<figure class="figure"><img src="' . self::e($media['src']) . '" srcset="' . self::e($media['srcset'])
            . '" sizes="(max-width: 760px) 100vw, 760px" width="' . (int) $media['width'] . '" height="' . (int) $media['height']
            . '" alt="' . self::e($media['alt']) . '" loading="lazy" decoding="async"><figcaption>'
            . ($caption !== '' ? self::e($caption) . ' ' : '')
            . '<span class="credit">' . self::e($labels['photo'] . $media['credit']) . '</span></figcaption></figure>';
    }

    /** @param array<string, string> $labels */
    private function related(array $d, BlockContext $context, array $labels): string
    {
        $article = $context->related((int) $d['article_id']);
        if ($article === null) {
            return '';
        }

        return '<aside class="related"><p class="kicker">' . self::e($labels['related']) . '</p><a href="' . self::e($article['url']) . '">'
            . self::e($article['title']) . '</a></aside>';
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
