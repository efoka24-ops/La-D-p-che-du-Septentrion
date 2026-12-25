<?php

declare(strict_types=1);

namespace App\Common\Text;

/** Adresse lisible à partir d'un titre : « Élection à Maroua » → « election-a-maroua ». */
final class Slug
{
    public const MAX = 120;

    public static function make(string $text): string
    {
        $text = trim($text);
        if ($text === '') {
            return '';
        }
        if (class_exists(\Transliterator::class)) {
            $t = \Transliterator::create('Any-Latin; Latin-ASCII; Lower()');
            $text = $t ? (string) $t->transliterate($text) : $text;
        } else {
            $text = strtolower((string) (iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text) ?: $text));
        }
        $text = strtolower(str_replace(['œ', 'æ', '’', "'"], ['oe', 'ae', '-', '-'], $text));
        $text = trim(preg_replace('/[^a-z0-9]+/', '-', $text) ?? '', '-');
        if (strlen($text) > self::MAX) {
            $text = rtrim(substr($text, 0, self::MAX), '-');
            // Coupe au dernier mot entier
            $cut = strrpos($text, '-');
            $text = $cut !== false && $cut > 40 ? substr($text, 0, $cut) : $text;
        }

        return $text;
    }
}
