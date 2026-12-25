<?php

declare(strict_types=1);

namespace App\Common\Cache;

/**
 * Cache HTML des pages publiques (plan, point 1) : /economie/slug est écrit dans
 * {dir}/economie/slug/index.html, qu'Apache sert sans lancer PHP (public/.htaccess).
 * Un répertoire vide désactive le cache (tests, développement).
 */
final class PageCache
{
    public function __construct(private string $dir)
    {
        $this->dir = rtrim($dir, '/\\');
    }

    public function enabled(): bool
    {
        return $this->dir !== '';
    }

    public function store(string $path, string $html): void
    {
        $file = $this->fileFor($path);
        if ($file === null) {
            return;
        }
        $folder = dirname($file);
        if (!is_dir($folder) && !@mkdir($folder, 0775, true) && !is_dir($folder)) {
            return;
        }
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $html) !== false) {
            @rename($tmp, $file);
        }
    }

    /** @param iterable<string> $paths adresses dont la page doit se régénérer à la prochaine visite */
    public function forget(iterable $paths): int
    {
        $n = 0;
        foreach ($paths as $path) {
            $file = $this->fileFor($path);
            if ($file !== null && is_file($file) && @unlink($file)) {
                $n++;
            }
        }

        return $n;
    }

    /** Vide tout le cache (changement de rubriques, de menu ou de gabarit). */
    public function clear(): void
    {
        if (!$this->enabled() || !is_dir($this->dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
    }

    private function fileFor(string $path): ?string
    {
        if (!$this->enabled()) {
            return null;
        }
        $path = trim(rawurldecode(parse_url($path, PHP_URL_PATH) ?: '/'), '/');
        if ($path !== '' && !preg_match('#^[a-z0-9-]+(/[a-z0-9-]+)*$#', $path)) {
            return null; // seules des adresses propres, jamais « .. » ni caractères spéciaux
        }

        return $this->dir . ($path === '' ? '' : '/' . $path) . '/index.html';
    }
}
