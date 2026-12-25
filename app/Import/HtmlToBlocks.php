<?php

declare(strict_types=1);

namespace App\Import;

/**
 * Convertit le HTML d'un article repris en blocs de l'éditeur (paragraphes, intertitres, listes,
 * citations, images). Le texte de chaque bloc passe ensuite par BlockCleaner, comme un texte collé :
 * HTML Purifier n'y laisse que gras, italique, souligné, barré, exposant, indice, saut de ligne et liens.
 * Scripts, styles, cadres, formulaires et codes courts WordPress sont retirés ici.
 */
final class HtmlToBlocks
{
    private const DROP = ['script', 'style', 'iframe', 'object', 'embed', 'form', 'noscript', 'svg', 'button', 'input', 'select', 'textarea', 'link', 'meta', 'video', 'audio', 'canvas'];
    private const INLINE = ['a', 'b', 'strong', 'i', 'em', 'u', 's', 'strike', 'del', 'sup', 'sub', 'br', 'span', 'font', 'small', 'big', 'abbr', 'cite', 'code', 'mark', 'q', 'time'];
    private const CONTAINERS = ['div', 'section', 'article', 'main', 'header', 'footer', 'aside', 'center', 'body'];

    /** @var list<array<string, mixed>> */
    private array $blocks = [];
    private string $pending = '';
    /** @var callable(string, string, string): ?int */
    private $image;
    private ?string $base = null;

    /**
     * @param callable(string, string, string): ?int $image adresse absolue, légende, crédit => identifiant du média
     * @return list<array<string, mixed>> blocs au format d'Editor.js, à nettoyer par BlockCleaner
     */
    public function convert(string $html, ?string $baseUrl, callable $image): array
    {
        $this->blocks = [];
        $this->pending = '';
        $this->image = $image;
        $this->base = $baseUrl ? rtrim($baseUrl, '/') : null;

        $html = $this->shortcodes($html);
        if (!preg_match('/<(p|h[1-6]|ul|ol|blockquote|figure|div|table)\b/i', $html)) {
            $html = $this->autop($html);
        }
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"?><div id="reprise-racine">' . $html . '</div>', LIBXML_NONET | LIBXML_HTML_NODEFDTD | LIBXML_HTML_NOIMPLIED);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $root = $doc->getElementById('reprise-racine') ?? $doc->documentElement;
        if ($root === null) {
            return [];
        }
        foreach (self::DROP as $tag) {
            foreach (iterator_to_array($doc->getElementsByTagName($tag)) as $node) {
                $node->parentNode?->removeChild($node);
            }
        }
        $this->walk($root);
        $this->flush();

        return $this->blocks;
    }

    private function walk(\DOMNode $parent): void
    {
        foreach (iterator_to_array($parent->childNodes) as $node) {
            if ($node instanceof \DOMText) {
                $this->pending .= htmlspecialchars($node->wholeText, ENT_NOQUOTES, 'UTF-8');
                continue;
            }
            if (!$node instanceof \DOMElement) {
                continue;
            }
            $tag = strtolower($node->tagName);
            if (in_array($tag, self::INLINE, true)) {
                if ($node->getElementsByTagName('img')->length > 0) {
                    $this->walk($node); // lien autour d'une image
                } else {
                    $this->pending .= $this->outer($node);
                }
                continue;
            }
            $this->flush();
            match (true) {
                $tag === 'img' => $this->image($node, '', ''),
                $tag === 'figure' => $this->figure($node),
                in_array($tag, ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'], true) => $this->add('header', ['text' => $this->inner($node), 'level' => max(2, min(4, (int) $tag[1]))]),
                in_array($tag, ['ul', 'ol'], true) => $this->add('list', ['style' => $tag === 'ol' ? 'ordered' : 'unordered', 'items' => $this->items($node)]),
                $tag === 'blockquote' => $this->add('quote', ['text' => $this->paragraphs($node), 'caption' => '']),
                $tag === 'p' || $tag === 'pre' => $this->paragraph($node),
                $tag === 'table' => $this->table($node),
                in_array($tag, self::CONTAINERS, true) => $this->walk($node),
                default => $this->walk($node),
            };
        }
    }

    /** Paragraphe ; ses images deviennent des blocs image à la suite. */
    private function paragraph(\DOMElement $node): void
    {
        $images = iterator_to_array($node->getElementsByTagName('img'));
        foreach ($images as $img) {
            $img->parentNode?->removeChild($img);
        }
        $this->add('paragraph', ['text' => $this->inner($node)]);
        foreach ($images as $img) {
            $this->image($img, '', '');
        }
    }

    private function figure(\DOMElement $node): void
    {
        $caption = '';
        $credit = '';
        foreach (iterator_to_array($node->getElementsByTagName('*')) as $child) {
            $class = strtolower((string) $child->getAttribute('class'));
            if (strtolower($child->tagName) === 'figcaption') {
                $caption = trim($child->textContent);
            } elseif (str_contains($class, 'credit') || str_contains($class, 'copyright')) {
                $credit = trim($child->textContent);
                $child->parentNode?->removeChild($child);
            }
        }
        if ($credit !== '' && $caption !== '') {
            $caption = trim(str_replace($credit, '', $caption));
        }
        foreach (iterator_to_array($node->getElementsByTagName('img')) as $img) {
            $this->image($img, $caption, $credit);
        }
    }

    private function image(\DOMElement $img, string $caption, string $credit): void
    {
        $src = trim($img->getAttribute('src'));
        $url = $this->absolute($src);
        $caption = $caption !== '' ? $caption : trim($img->getAttribute('alt') ?: $img->getAttribute('title'));
        if ($url === null) {
            return;
        }
        $id = ($this->image)($url, $caption, $credit);
        if ($id !== null) {
            $this->add('image', ['media_id' => $id, 'caption' => $caption]);
        }
    }

    /** @return list<array{content: string, items: list<mixed>}> */
    private function items(\DOMElement $list): array
    {
        $out = [];
        foreach (iterator_to_array($list->childNodes) as $li) {
            if (!$li instanceof \DOMElement || strtolower($li->tagName) !== 'li') {
                continue;
            }
            $children = [];
            foreach (iterator_to_array($li->childNodes) as $child) {
                if ($child instanceof \DOMElement && in_array(strtolower($child->tagName), ['ul', 'ol'], true)) {
                    $children = [...$children, ...$this->items($child)];
                    $li->removeChild($child);
                }
            }
            $out[] = ['content' => $this->inner($li), 'items' => $children];
        }

        return $out;
    }

    /** Citation : ses paragraphes séparés par un saut de ligne. */
    private function paragraphs(\DOMElement $node): string
    {
        $parts = [];
        foreach (iterator_to_array($node->childNodes) as $child) {
            $parts[] = $child instanceof \DOMElement && in_array(strtolower($child->tagName), ['p', 'div'], true) ? $this->inner($child) : $this->outer($child);
        }

        return trim(implode('<br>', array_filter(array_map('trim', $parts), fn ($p) => $p !== '')));
    }

    /** Tableau : une ligne de texte par rangée (l'éditeur n'a pas de bloc tableau). */
    private function table(\DOMElement $node): void
    {
        foreach (iterator_to_array($node->getElementsByTagName('tr')) as $row) {
            $cells = [];
            foreach (iterator_to_array($row->childNodes) as $cell) {
                if ($cell instanceof \DOMElement) {
                    $cells[] = trim($cell->textContent);
                }
            }
            $this->add('paragraph', ['text' => htmlspecialchars(implode(' · ', array_filter($cells)), ENT_NOQUOTES, 'UTF-8')]);
        }
    }

    /** @param array<string, mixed> $data */
    private function add(string $type, array $data): void
    {
        $this->blocks[] = ['type' => $type, 'data' => $data];
    }

    private function flush(): void
    {
        if (trim(strip_tags(str_replace('&nbsp;', ' ', $this->pending))) !== '') {
            $this->add('paragraph', ['text' => trim($this->pending)]);
        }
        $this->pending = '';
    }

    private function inner(\DOMNode $node): string
    {
        $html = '';
        foreach ($node->childNodes as $child) {
            $html .= $this->outer($child);
        }

        return trim($html);
    }

    private function outer(\DOMNode $node): string
    {
        return (string) $node->ownerDocument?->saveHTML($node);
    }

    private function absolute(string $src): ?string
    {
        if ($src === '' || str_starts_with($src, 'data:')) {
            return null;
        }
        if (preg_match('#^https?://#i', $src)) {
            return $src;
        }
        if (str_starts_with($src, '//')) {
            return 'https:' . $src;
        }
        if ($this->base === null) {
            return null;
        }

        return $this->base . '/' . ltrim($src, '/');
    }

    /** Codes courts WordPress : [caption] devient une figure légendée, les autres sont retirés. */
    private function shortcodes(string $html): string
    {
        $html = preg_replace(
            '#\[caption[^\]]*\]\s*((?:<a[^>]*>\s*)?<img[^>]*>(?:\s*</a>)?)\s*(.*?)\[/caption\]#is',
            '<figure>$1<figcaption>$2</figcaption></figure>',
            $html,
        ) ?? $html;

        return preg_replace('#\[/?[a-z_][a-z0-9_-]*(?:\s[^\]]*)?\]#i', '', $html) ?? $html;
    }

    /** Texte sans balises de paragraphe (WordPress) : les lignes vides séparent les paragraphes. */
    private function autop(string $html): string
    {
        $out = '';
        foreach (preg_split('/\R\s*\R/', trim($html)) ?: [] as $chunk) {
            $chunk = trim($chunk);
            if ($chunk === '') {
                continue;
            }
            $out .= preg_match('/^<(h[1-6]|ul|ol|blockquote|figure|img|table|div)\b/i', $chunk) ? $chunk : '<p>' . nl2br($chunk, false) . '</p>';
        }

        return $out;
    }
}
