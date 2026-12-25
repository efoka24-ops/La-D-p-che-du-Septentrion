<?php

declare(strict_types=1);

namespace App\Public;

/**
 * Adresses publiques (contracts/routes.md) : français à la racine, anglais sous /en/.
 * Un article vit sous sa rubrique de premier niveau : /politique/{slug}, /en/politics/{slug}.
 */
final class Urls
{
    public static function prefix(string $lang): string
    {
        return $lang === 'en' ? '/en' : '';
    }

    public static function home(string $lang): string
    {
        return $lang === 'en' ? '/en/' : '/';
    }

    public static function article(string $lang, string $sectionSlug, string $slug): string
    {
        return self::prefix($lang) . '/' . $sectionSlug . '/' . $slug;
    }

    public static function section(string $lang, string ...$slugs): string
    {
        return self::prefix($lang) . '/' . implode('/', $slugs);
    }

    /** Pages fixes, nommées dans chaque langue. */
    public static function page(string $lang, string $name): string
    {
        $pages = [
            'fil-info' => ['fr' => '/fil-info', 'en' => '/en/news-wire'],
            'recherche' => ['fr' => '/recherche', 'en' => '/en/search'],
            'abonnement' => ['fr' => '/abonnement', 'en' => '/en/subscribe'],
            'auteur' => ['fr' => '/auteur', 'en' => '/en/author'],
            'tag' => ['fr' => '/tag', 'en' => '/en/tag'],
            'dossier' => ['fr' => '/dossier', 'en' => '/en/file'],
            'a-propos' => ['fr' => '/a-propos', 'en' => '/en/about'],
            'mentions-legales' => ['fr' => '/mentions-legales', 'en' => '/en/legal-notice'],
            'confidentialite' => ['fr' => '/confidentialite', 'en' => '/en/privacy'],
            'conditions' => ['fr' => '/conditions', 'en' => '/en/terms'],
            'contact' => ['fr' => '/contact', 'en' => '/en/contact'],
        ];

        return $pages[$name][$lang] ?? $pages[$name]['fr'];
    }
}
