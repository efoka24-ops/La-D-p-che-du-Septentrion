<?php

declare(strict_types=1);

/*
 * Cron Camoo, chaque minute :
 *   * * * * * php /chemin/vers/bin/cron.php >> /chemin/vers/storage/logs/cron.log 2>&1
 * Un verrou empêche deux passages simultanés ; le passage s'arrête après 50 secondes.
 */

use App\Common\Config;
use App\Common\Jobs\Queue;
use App\Common\Jobs\Worker;
use App\Kernel;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

$lock = fopen($root . '/storage/cron.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0); // un passage est déjà en cours
}

$container = Kernel::container(Config::fromFile($root . '/.env'));
$handlers = (require $root . '/app/jobs.php')($container);
$result = (new Worker($container->get(Queue::class), $handlers))->run('default', 50.0);

if ($result['done'] + $result['failed'] > 0) {
    printf("[%s] tâches faites : %d, en échec : %d\n", gmdate('c'), $result['done'], $result['failed']);
}

flock($lock, LOCK_UN);
fclose($lock);
