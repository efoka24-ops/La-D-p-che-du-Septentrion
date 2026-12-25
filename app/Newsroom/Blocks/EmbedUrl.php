<?php

declare(strict_types=1);

namespace App\Newsroom\Blocks;

/**
 * Lien vidéo ou son accepté (FR-005) : YouTube, Facebook ou SoundCloud seulement.
 * Aucun fichier vidéo ou audio n'est hébergé ; le lecteur n'est chargé qu'au clic.
 */
final class EmbedUrl
{
    public const SERVICES = ['youtube' => 'YouTube', 'facebook' => 'Facebook', 'soundcloud' => 'SoundCloud'];

    private function __construct(
        public readonly string $service,
        public readonly string $url,
        public readonly string $embed,
        public readonly ?string $id = null,
    ) {
    }

    public static function parse(string $raw): ?self
    {
        $parts = Url::parts($raw);
        if ($parts === null) {
            return null;
        }
        [$host, $path, $query] = $parts;

        if (in_array($host, ['youtube.com', 'youtu.be', 'youtube-nocookie.com'], true)) {
            $id = null;
            if ($host === 'youtu.be') {
                $id = trim($path, '/');
            } elseif (preg_match('#^/(?:shorts|embed|live)/([^/]+)/?$#', $path, $m)) {
                $id = $m[1];
            } elseif ($path === '/watch') {
                $id = $query['v'] ?? null;
            }
            if (!is_string($id) || !preg_match('/^[A-Za-z0-9_-]{11}$/', $id)) {
                return null;
            }

            return new self('youtube', "https://www.youtube.com/watch?v=$id", "https://www.youtube-nocookie.com/embed/$id", $id);
        }

        if ($host === 'fb.watch' && preg_match('#^/[A-Za-z0-9_-]+/?$#', $path)) {
            $url = 'https://fb.watch' . rtrim($path, '/') . '/';

            return new self('facebook', $url, self::facebookPlayer($url));
        }
        if ($host === 'facebook.com') {
            if ($path === '/watch' || $path === '/watch/') {
                $v = $query['v'] ?? '';
                if (!is_string($v) || !preg_match('/^[0-9]{5,25}$/', $v)) {
                    return null;
                }
                $url = "https://www.facebook.com/watch/?v=$v";
            } elseif (preg_match('#^/[A-Za-z0-9.\-_]+/videos/(?:[A-Za-z0-9.\-_]+/)?[0-9]{5,25}/?$#', $path) || preg_match('#^/reel/[0-9]{5,25}/?$#', $path)) {
                $url = 'https://www.facebook.com' . $path;
            } else {
                return null;
            }

            return new self('facebook', $url, self::facebookPlayer($url));
        }

        if ($host === 'soundcloud.com' && preg_match('#^/[A-Za-z0-9_-]+/[A-Za-z0-9_-]+(?:/s-[A-Za-z0-9]+)?/?$#', $path)) {
            $url = 'https://soundcloud.com' . rtrim($path, '/');

            return new self('soundcloud', $url, 'https://w.soundcloud.com/player/?url=' . rawurlencode($url) . '&visual=false');
        }

        return null;
    }

    private static function facebookPlayer(string $url): string
    {
        return 'https://www.facebook.com/plugins/video.php?href=' . rawurlencode($url) . '&show_text=false';
    }
}
