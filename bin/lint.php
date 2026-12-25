<?php

declare(strict_types=1);

/* Vérifie la syntaxe de tous les fichiers PHP du projet (php -l), hors vendor. */

$root = dirname(__DIR__);
$failed = 0;
$count = 0;
foreach (['app', 'bin', 'public', 'tests', 'database'] as $dir) {
    if (!is_dir("$root/$dir")) {
        continue;
    }
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $count++;
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file->getPathname()) . ' 2>&1', $output, $code);
        if ($code !== 0) {
            $failed++;
            echo implode("\n", $output), "\n";
        }
        $output = [];
    }
}

echo "$count fichiers vérifiés, $failed en erreur.\n";
exit($failed > 0 ? 1 : 0);
