<?php

declare(strict_types=1);

namespace App\Newsroom\Blocks;

use App\Kernel;
use HTMLPurifier;
use HTMLPurifier_Config;

/**
 * Nettoyage du texte des blocs par HTML Purifier (US2, scénario 2).
 * Seule une mise en forme de phrase est gardée : gras, italique, souligné, barré,
 * exposant, indice, saut de ligne et liens http, https ou mailto.
 * Tout le reste (styles, classes, balises Word, scripts, images, cadres) est retiré.
 */
final class HtmlCleaner
{
    public const INLINE = 'b,strong,i,em,u,s,sup,sub,br,a[href]';

    private ?HTMLPurifier $inline = null;
    private ?HTMLPurifier $plain = null;

    public function __construct(private ?string $cacheDir = null)
    {
        $this->cacheDir ??= Kernel::ROOT . '/storage/cache/purifier';
    }

    /** Texte enrichi autorisé dans un paragraphe, un intertitre, une citation ou un encadré. */
    public function inline(string $html): string
    {
        $this->inline ??= $this->purifier(self::INLINE);
        $clean = $this->inline->purify($this->normalise($html));
        // Liens sortants : ni référent transmis, ni poids de référencement
        $clean = preg_replace('/<a href="([^"]*)">/', '<a href="$1" rel="noopener noreferrer nofollow">', $clean) ?? '';

        return trim(preg_replace('/(?:\s|&nbsp;|\x{00A0})+/u', ' ', $clean) ?? '');
    }

    /** Texte brut : aucune balise, entités décodées, espaces réduits. */
    public function text(string $html): string
    {
        $this->plain ??= $this->purifier('');
        $text = html_entity_decode($this->plain->purify($this->normalise($html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    private function normalise(string $html): string
    {
        // Retire les caractères de contrôle et les commentaires conditionnels de Word
        $html = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $html) ?? '';

        return preg_replace('/<!--.*?-->/s', '', $html) ?? '';
    }

    private function purifier(string $allowed): HTMLPurifier
    {
        $config = HTMLPurifier_Config::createDefault();
        $config->set('Core.Encoding', 'UTF-8');
        $config->set('HTML.Doctype', 'HTML 4.01 Transitional');
        $config->set('HTML.Allowed', $allowed);
        $config->set('URI.AllowedSchemes', ['http' => true, 'https' => true, 'mailto' => true]);
        $config->set('AutoFormat.RemoveEmpty', true);
        $config->set('Core.RemoveProcessingInstructions', true);
        if ($this->cacheDir !== null && (is_dir($this->cacheDir) || @mkdir($this->cacheDir, 0775, true)) && is_writable($this->cacheDir)) {
            $config->set('Cache.SerializerPath', $this->cacheDir);
        } else {
            $config->set('Cache.DefinitionImpl', null);
        }

        return new HTMLPurifier($config);
    }
}
