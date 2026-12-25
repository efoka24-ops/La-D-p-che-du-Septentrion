<?php

declare(strict_types=1);

/*
 * Sauvegarde de la base (T102) :
 *   php bin/backup.php                 sauvegarde maintenant
 *   php bin/backup.php list            fichiers gardés
 *   php bin/backup.php restore FICHIER restaure dans la base du .env (au même niveau de migrations)
 */

use App\Common\Backup\Backup;
use App\Common\Config;
use App\Common\Database\Connection;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

$config = Config::fromFile($root . '/.env');
$backup = new Backup(Connection::fromConfig($config), (string) ($config->get('BACKUP_DIR') ?: $root . '/storage/sauvegardes'), (int) ($config->get('BACKUP_KEEP') ?: 14));

switch ($argv[1] ?? 'dump') {
    case 'list':
        foreach ($backup->files() as $f) {
            printf("%s  %s\n", basename($f), number_format((int) filesize($f) / 1024, 0, ',', ' ') . ' Ko');
        }
        break;
    case 'restore':
        $file = $argv[2] ?? '';
        if (!is_file($file)) {
            fwrite(STDERR, "Fichier introuvable : $file\n");
            exit(2);
        }
        fwrite(STDOUT, "Restaurer $file remplace tout le contenu de la base. Tapez OUI pour continuer : ");
        if (trim((string) fgets(STDIN)) !== 'OUI') {
            exit(1);
        }
        echo $backup->restore($file) . " lignes restaurées.\n";
        break;
    default:
        echo 'Sauvegarde : ' . $backup->dump() . "\n";
}
