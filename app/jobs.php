<?php

declare(strict_types=1);

use App\Common\Container;
use App\Common\Jobs\JobHandler;

/**
 * Traitements de la file, par nom. Les modules ajoutent les leurs (envoi d'e-mail,
 * import de reprise, alertes…) sous forme de fabriques, instanciées seulement si besoin.
 *
 * @return array<string, callable():JobHandler>
 */
return static function (Container $c): array {
    return [
        // US18 : import de reprise par paquets de 200 (T068)
        \App\Import\Reprise::JOB => fn () => new \App\Import\ImportJob($c->get(\App\Import\Reprise::class), $c->get(\App\Common\Jobs\Queue::class)),
    ];
};
