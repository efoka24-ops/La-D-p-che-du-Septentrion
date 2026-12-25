<?php

declare(strict_types=1);

// T058 : temps de réponse de la recherche sur N articles de test (20 000 par défaut).
// Base SQLite en mémoire par défaut ; « --env=chemin/.env » vise une base MySQL de préproduction,
// jamais la production (refusé si APP_ENV=production).
//   php bin/bench-search.php [--articles=20000] [--env=.env.preprod]

use App\Common\Config;
use App\Common\Database\Connection;
use App\Common\Database\Migrator;
use App\Public\Listings;
use App\Public\Search;

require __DIR__ . '/../vendor/autoload.php';

$options = getopt('', ['articles::', 'env::']);
$n = (int) ($options['articles'] ?? 20000);
if (isset($options['env'])) {
    $config = Config::fromFile((string) $options['env']);
    if ($config->get('APP_ENV') === 'production') {
        fwrite(STDERR, "Refusé : pas de données de test en production.\n");
        exit(1);
    }
    $pdo = Connection::fromConfig($config);
} else {
    $pdo = Connection::memory();
}
(new Migrator($pdo, __DIR__ . '/../database/migrations'))->migrate();

$words = ['coton', 'élevage', 'Garoua', 'Maroua', 'Ngaoundéré', 'route', 'école', 'santé', 'marché', 'pluie', 'récolte', 'Logone', 'Bénoué', 'commune', 'jeunesse', 'football', 'budget', 'élection', 'frontière', 'pont'];
$pick = fn (int $k) => implode(' ', array_map(fn () => $words[array_rand($words)], range(1, $k)));
$now = gmdate('Y-m-d H:i:s');
$pdo->exec("INSERT INTO users (name, email, status, created_at, updated_at) VALUES ('Banc', 'banc@exemple.test', 'active', '$now', '$now')");
$pdo->exec("INSERT INTO sections (name_fr, name_en, slug_fr, slug_en, created_at) VALUES ('Société', 'Society', 'societe', 'society', '$now')");

$started = microtime(true);
$pdo->beginTransaction();
$article = $pdo->prepare("INSERT INTO articles (section_id, status, origin, created_by, created_at, updated_at, published_at, first_published_at) VALUES (1, 'publie', 'natif', 1, ?, ?, ?, ?)");
$translation = $pdo->prepare('INSERT INTO article_translations (article_id, lang, title, slug, lede, body_text, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
for ($i = 1; $i <= $n; $i++) {
    $at = gmdate('Y-m-d H:i:s', time() - $i * 3600);
    $article->execute([$at, $at, $at, $at]);
    $id = (int) $pdo->lastInsertId();
    foreach (['fr', 'en'] as $lang) {
        $translation->execute([$id, $lang, ucfirst($pick(6)), "$lang-article-$id", $pick(25), $pick(600), $at]);
    }
    if ($i % 2000 === 0) {
        $pdo->commit();
        $pdo->beginTransaction();
        fwrite(STDERR, "  $i articles\n");
    }
}
$pdo->commit();
printf("%d articles créés en %.1f s\n", $n, microtime(true) - $started);

$search = new Search($pdo, new Listings($pdo));
foreach (['coton', 'récolte Logone', 'football Garoua budget', 'introuvable'] as $q) {
    $times = [];
    foreach (range(1, 5) as $run) {
        $t = microtime(true);
        $result = $search->search('fr', $q);
        $times[] = (microtime(true) - $t) * 1000;
    }
    sort($times);
    printf("« %s » : %d résultats, médiane %.0f ms, pire %.0f ms (objectif : moins de 1 000 ms)\n", $q, $result['total'], $times[2], $times[4]);
}
