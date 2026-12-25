<?php

declare(strict_types=1);

namespace App\Import;

/**
 * Un article lu dans la source de la reprise, quel que soit son format (T068).
 * Les textes sont encore bruts : le nettoyage se fait à l'import, comme pour un texte collé.
 */
final class SourceItem
{
    /**
     * @param list<string> $tags
     * @param array{title: string, lede: string, html: string}|null $en traduction anglaise d'origine, s'il y en a une
     */
    public function __construct(
        public readonly string $id,
        public readonly string $title,
        public readonly string $html,
        public readonly ?string $date = null, // UTC, AAAA-MM-JJ HH:MM:SS
        public readonly string $lede = '',
        public readonly ?string $url = null,
        public readonly string $author = '',
        public readonly string $section = '',
        public readonly array $tags = [],
        public readonly ?string $image = null,
        public readonly string $imageCaption = '',
        public readonly string $imageCredit = '',
        public readonly bool $paid = false,
        public readonly ?array $en = null,
    ) {
    }

    /** Date de la source (ISO 8601 avec fuseau, ou « AAAA-MM-JJ HH:MM:SS » en heure du Cameroun) en UTC. */
    public static function utc(string $value, string $defaultZone = 'Africa/Douala'): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        try {
            $date = new \DateTimeImmutable($value, new \DateTimeZone($defaultZone));
        } catch (\Exception) {
            return null;
        }

        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
