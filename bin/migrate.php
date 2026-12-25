<?php

declare(strict_types=1);

/*
 * Applique les migrations en attente (CI, poste local, ou serveur si SSH).
 * Sans SSH, infra/deploy.ps1 appelle POST /_deploy/migrate à la place.
 */

use App\Common\Config;
use App\Common\Database\Connection;
use App\Common\Database\Migrator;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

$pdo = Connection::fromConfig(Config::fromFile($root . '/.env'));
$applied = (new Migrator($pdo, $root . '/database/migrations'))->migrate();

echo $applied === [] ? "Aucune migration en attente.\n" : 'Appliquées : ' . implode(', ', $applied) . "\n";
