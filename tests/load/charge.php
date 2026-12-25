<?php

declare(strict_types=1);

/**
 * Test de charge (T056, SC-005) : N lectures simultanées sur la préproduction, balise de mesure comprise.
 * Chaque « lecteur » ouvre une page (accueil, rubrique ou article tirés de la page d'accueil) puis
 * envoie la balise de lecture, comme le ferait un navigateur.
 *
 *   php tests/load/charge.php http://ladepeche.trugroup.cm 500 [tours=3]
 *
 * Succès attendu (SC-005) : aucune erreur, 95 % des pages en moins de 2 s.
 */
[$_, $base, $concurrency, $rounds] = $argv + [1 => '', 2 => '50', 3 => '3'];
$base = rtrim($base, '/');
$concurrency = max(1, (int) $concurrency);
$rounds = max(1, (int) $rounds);
if ($base === '') {
    fwrite(STDERR, "Usage : php tests/load/charge.php <adresse du site> <lectures simultanées> [tours]\n");
    exit(2);
}

$home = (string) @file_get_contents($base . '/');
preg_match_all('#href="(/(?!assets/|media/|en/|redaction)[a-z0-9-]+(?:/[a-z0-9-]+)?)"#', $home, $m);
$paths = array_values(array_unique(array_merge(['/'], $m[1])));
if (count($paths) < 2) {
    fwrite(STDERR, "Page d'accueil illisible ou sans lien : $base\n");
    exit(2);
}
/**
 * Lance des requêtes en parallèle.
 *
 * @param list<array{string, bool}> $requests [adresse, POST ?]
 * @return list<array{string, int, float, string, string}> [adresse, code, durée, corps, erreur]
 */
function batch(array $requests, int $concurrency): array
{
    $mh = curl_multi_init();
    curl_multi_setopt($mh, CURLMOPT_MAX_TOTAL_CONNECTIONS, $concurrency);
    $handles = [];
    foreach ($requests as [$url, $post]) {
        $h = curl_init($url);
        curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_USERAGENT => 'dds-test-de-charge', CURLOPT_ENCODING => '']);
        if ($post) {
            curl_setopt_array($h, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => '']);
        }
        curl_multi_add_handle($mh, $h);
        $handles[] = [$h, $url];
    }
    do {
        $status = curl_multi_exec($mh, $running);
        if ($running) {
            curl_multi_select($mh, 1.0);
        }
    } while ($running && $status === CURLM_OK);
    $out = [];
    foreach ($handles as [$h, $url]) {
        $out[] = [$url, (int) curl_getinfo($h, CURLINFO_HTTP_CODE), (float) curl_getinfo($h, CURLINFO_TOTAL_TIME), (string) curl_multi_getcontent($h), curl_error($h)];
        curl_multi_remove_handle($mh, $h);
        curl_close($h);
    }
    curl_multi_close($mh);

    return $out;
}

$times = [];
$errors = [];
$beacons = 0;
$started = microtime(true);
for ($r = 0; $r < $rounds; $r++) {
    $pages = [];
    for ($i = 0; $i < $concurrency; $i++) {
        $pages[] = [$base . $paths[array_rand($paths)], false];
    }
    $follow = [];
    foreach (batch($pages, $concurrency) as [$url, $code, $time, $body, $error]) {
        $times[] = $time;
        if ($code < 200 || $code >= 400) {
            $errors[] = "page $code $url" . ($error ? " ($error)" : '');
        }
        if (preg_match('#data-measure="([^"]+)"#', $body, $id)) {
            $follow[] = [$base . '/m.php?a=' . rawurlencode($id[1]) . '&e=v&s=direct', true]; // balise de lecture, comme site.js
        }
    }
    foreach (batch($follow, $concurrency) as [$url, $code, , , $error]) {
        $beacons++;
        if ($code < 200 || $code >= 400) {
            $errors[] = "balise $code $url" . ($error ? " ($error)" : '');
        }
    }
}
sort($times);
$pct = fn (float $p) => $times[(int) min(count($times) - 1, floor($p * count($times)))] ?? 0.0;
printf("%d lectures simultanées × %d tours : %d pages, balises : %s, en %.1f s\n", $concurrency, $rounds, count($times), $beacons . ' envoyées', microtime(true) - $started);
printf("Temps des pages : médiane %.2f s, 95 %% %.2f s, max %.2f s\n", $pct(0.5), $pct(0.95), end($times) ?: 0);
printf("Erreurs : %d\n", count($errors));
foreach (array_slice(array_count_values(array_map(fn ($e) => implode(' ', array_slice(explode(' ', $e), 0, 2)), $errors)), 0, 10) as $kind => $n) {
    echo "  $kind : $n\n";
}
exit($errors === [] && $pct(0.95) < 2.0 ? 0 : 1);
