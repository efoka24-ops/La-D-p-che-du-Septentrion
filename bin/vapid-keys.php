<?php

declare(strict_types=1);

// Génère une paire de clés VAPID pour les alertes (T083), à recopier dans .env :
//   php bin/vapid-keys.php
require dirname(__DIR__) . '/vendor/autoload.php';

$keys = App\Integrations\Push\Vapid::generate();
echo "VAPID_PUBLIC_KEY={$keys['public']}\n";
echo "VAPID_PRIVATE_KEY={$keys['private']}\n";
echo "VAPID_SUBJECT=mailto:redaction@exemple.cm\n";
