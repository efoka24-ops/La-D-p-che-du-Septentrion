<?php

declare(strict_types=1);

namespace App\Import;

/**
 * Export WordPress (WXR, Outils › Exporter) : articles publiés seulement, avec leur image mise en avant,
 * leur rubrique (première catégorie), leurs mots-clés et le nom affiché de l'auteur.
 * Lecture en continu (XMLReader) : un export de plusieurs milliers d'articles tient en mémoire.
 */
final class WxrReader implements SourceReader
{
    private const WP = 'http://wordpress.org/export/';

    public function items(string $path): \Generator
    {
        // Premier passage : auteurs et pièces jointes (elles peuvent venir après les articles)
        $authors = [];
        $attachments = [];
        foreach ($this->elements($path) as $node) {
            if ($node->getName() === 'author') {
                $wp = $this->wp($node);
                $authors[(string) $wp->author_login] = trim((string) $wp->author_display_name);
                continue;
            }
            $wp = $this->wp($node);
            if ((string) $wp->post_type === 'attachment') {
                $attachments[(string) $wp->post_id] = [
                    'url' => trim((string) $wp->attachment_url),
                    'caption' => trim((string) $node->children('http://wordpress.org/export/1.2/excerpt/')->encoded),
                ];
            }
        }

        $position = 0;
        foreach ($this->elements($path) as $node) {
            if ($node->getName() !== 'item') {
                continue;
            }
            $wp = $this->wp($node);
            if ((string) $wp->post_type !== 'post' || (string) $wp->status !== 'publish') {
                continue;
            }
            $id = trim((string) $wp->post_id);
            if ($id === '') {
                yield $position++ => 'Article sans identifiant WordPress (wp:post_id).';
                continue;
            }
            $section = '';
            $tags = [];
            foreach ($node->category as $category) {
                $domain = (string) $category['domain'];
                if ($domain === 'category' && $section === '') {
                    $section = trim((string) $category);
                } elseif ($domain === 'post_tag') {
                    $tags[] = trim((string) $category);
                }
            }
            $thumbnail = null;
            foreach ($wp->postmeta as $meta) {
                if ((string) $meta->meta_key === '_thumbnail_id') {
                    $thumbnail = $attachments[trim((string) $meta->meta_value)] ?? null;
                }
            }
            $login = trim((string) $node->children('http://purl.org/dc/elements/1.1/')->creator);
            $date = trim((string) $wp->post_date_gmt);
            $date = $date !== '' && !str_starts_with($date, '0000') ? SourceItem::utc($date, 'UTC') : SourceItem::utc((string) $wp->post_date);

            yield $position++ => new SourceItem(
                id: 'wp-' . $id,
                title: trim((string) $node->title),
                html: (string) $node->children('http://purl.org/rss/1.0/modules/content/')->encoded,
                date: $date,
                lede: trim((string) $node->children('http://wordpress.org/export/1.2/excerpt/')->encoded),
                url: trim((string) $node->link) ?: null,
                author: $authors[$login] ?? $login,
                section: $section,
                tags: $tags,
                image: $thumbnail['url'] ?? null ?: null,
                imageCaption: $thumbnail['caption'] ?? '',
            );
        }
    }

    /** @return \Generator<int, \SimpleXMLElement> éléments <item> et <wp:author> du canal */
    private function elements(string $path): \Generator
    {
        $reader = new \XMLReader();
        if (!@$reader->open($path, null, LIBXML_NONET | LIBXML_COMPACT)) {
            throw new \RuntimeException('Export WordPress illisible.');
        }
        try {
            while (@$reader->read()) {
                if ($reader->nodeType !== \XMLReader::ELEMENT || !in_array($reader->localName, ['item', 'author'], true)) {
                    continue;
                }
                if ($reader->localName === 'author' && !str_starts_with((string) $reader->namespaceURI, self::WP)) {
                    continue;
                }
                $xml = $reader->readOuterXml();
                $wrapper = @simplexml_load_string($this->withNamespaces($xml), 'SimpleXMLElement', LIBXML_NOCDATA | LIBXML_NONET);
                $node = $wrapper === false ? null : ($reader->localName === 'item' ? $wrapper->item[0] : $wrapper->children('http://wordpress.org/export/1.2/')->author[0]);
                if ($node !== null) {
                    yield $node;
                }
                $reader->next();
            }
        } finally {
            $reader->close();
        }
    }

    /** readOuterXml garde les préfixes mais pas toujours leur déclaration : on la remet. */
    private function withNamespaces(string $xml): string
    {
        $ns = 'xmlns:wp="http://wordpress.org/export/1.2/" xmlns:excerpt="http://wordpress.org/export/1.2/excerpt/" '
            . 'xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:dc="http://purl.org/dc/elements/1.1/"';

        return '<wxr ' . $ns . '>' . $xml . '</wxr>';
    }

    private function wp(\SimpleXMLElement $node): \SimpleXMLElement
    {
        return $node->children('http://wordpress.org/export/1.2/');
    }
}
