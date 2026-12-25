<?php

declare(strict_types=1);

/*
 * Reprise des contenus (US18) en ligne de commande, si l'hébergement le permet :
 *   php bin/reprise.php
 * Traite toute la file d'import sans attendre le cron (mêmes paquets de 200, même reprise après arrêt).
 */

use App\Common\Config;
use App\Common\Jobs\Queue;
use App\Common\Jobs\Worker;
use App\Import\Reprise;
use App\Kernel;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

$container = Kernel::container(Config::fromFile($root . '/.env'));
$handlers = array_intersect_key((require $root . '/app/jobs.php')($container), [Reprise::JOB => true]);
$queue = $container->get(Queue::class);
$worker = new Worker($queue, $handlers);
$total = 0;
do {
    $result = $worker->run('default', 3600.0, 1);
    $total += $result['done'];
    if ($result['failed'] > 0) {
        fwrite(STDERR, "Un paquet a échoué : il sera retenté plus tard par le cron.\n");
        break;
    }
} while ($result['done'] > 0);
printf("%d paquet(s) d'import traité(s).\n", $total);
