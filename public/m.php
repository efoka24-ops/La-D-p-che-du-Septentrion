<?php

declare(strict_types=1);

// Balise de mesure d'audience (T054) : ni framework, ni base, ni session, ni cookie.
$root = is_file(__DIR__ . '/app-root.php') ? require __DIR__ . '/app-root.php' : dirname(__DIR__);
require $root . '/app/Public/Metrics/Beacon.php';

$headers = (new App\Public\Metrics\Beacon($root . '/storage/metrics'))->handle($_GET, (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
http_response_code(204);
foreach ($headers as $name => $value) {
    header("$name: $value");
}
