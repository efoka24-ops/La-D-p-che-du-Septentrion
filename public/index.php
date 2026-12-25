<?php

declare(strict_types=1);

use App\Common\Config;
use App\Kernel;

// Sur Camoo, le code peut vivre hors de la racine web : infra/deploy.ps1 écrit alors
// app-root.php à côté de ce fichier, qui renvoie le chemin du dossier de l'application.
// Serveur de développement (php -S) : laisser passer les fichiers existants.
if (PHP_SAPI === 'cli-server' && is_file(__DIR__ . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH))) {
    return false;
}

$root = is_file(__DIR__ . '/app-root.php') ? require __DIR__ . '/app-root.php' : dirname(__DIR__);

require $root . '/vendor/autoload.php';

Kernel::create(Config::fromFile($root . '/.env'))->run();
