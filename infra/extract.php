<?php
/*
 * Décompresseur à usage unique déposé par infra/deploy.ps1 -Archive (disposition Single).
 * Vérifie le jeton de déploiement (seule son empreinte figure ici), décompresse l'archive
 * à la racine du site, puis s'efface avec l'archive. Ne dépend pas de vendor/.
 */
declare(strict_types=1);

header('Content-Type: application/json');
$fail = function (int $code, string $message): void {
    http_response_code($code);
    echo json_encode(['error' => $message]);
    exit;
};
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    $fail(405, 'POST attendu');
}
$token = (string) ($_SERVER['HTTP_X_DEPLOY_TOKEN'] ?? '');
if (!hash_equals('__TOKEN_HASH__', hash('sha256', $token))) {
    $fail(403, 'jeton refusé');
}

$root = dirname(__DIR__);
$archive = $root . '/storage/__ARCHIVE__';
$zip = new ZipArchive();
if ($zip->open($archive) !== true) {
    $fail(500, 'archive illisible');
}
$names = [];
for ($i = 0; $i < $zip->numFiles; $i++) {
    $name = (string) $zip->getNameIndex($i);
    if ($name === '' || str_ends_with($name, '/')) {
        continue;
    }
    if (str_contains($name, '..') || str_starts_with($name, '/') || str_contains($name, '\\') || str_contains($name, ':')) {
        $fail(400, 'chemin refusé : ' . $name);
    }
    $names[] = $name;
}
// public/index.php en dernier : le nouveau code est en place avant que le site ne l'utilise
usort($names, fn ($a, $b) => [$a === 'public/index.php', $a] <=> [$b === 'public/index.php', $b]);

$written = 0;
foreach ($names as $name) {
    $target = $root . '/' . $name;
    $dir = dirname($target);
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
        $fail(500, 'dossier impossible : ' . $name);
    }
    $data = $zip->getFromName($name);
    $tmp = $target . '.envoi';
    if ($data === false || file_put_contents($tmp, $data) === false || !rename($tmp, $target)) {
        @unlink($tmp);
        $fail(500, 'écriture impossible : ' . $name);
    }
    $written++;
}
$zip->close();
@unlink($archive);

// Gabarits compilés (Twig ne relit pas les fichiers en production) et pages en cache : à refaire avec le nouveau code
$clear = function (string $dir) use (&$clear): void {
    foreach (glob($dir . '/{,.}[!.]*', GLOB_BRACE) ?: [] as $path) {
        if (basename($path) === '.gitkeep') {
            continue;
        }
        is_dir($path) && !is_link($path) ? ($clear($path) || @rmdir($path)) : @unlink($path);
    }
};
$clear($root . '/storage/cache/twig');
$clear($root . '/public/cache');
if (function_exists('opcache_reset')) {
    @opcache_reset();
}
@unlink(__FILE__);
echo json_encode(['written' => $written]);
