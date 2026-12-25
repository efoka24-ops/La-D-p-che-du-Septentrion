<?php

declare(strict_types=1);

namespace App\Common\Database;

use PDO;
use RuntimeException;

/**
 * Applique les fichiers database/migrations/NNNN_nom.sql dans l'ordre, une seule fois chacun.
 *
 * Les fichiers sont écrits pour MySQL 8 et SQLite (tests) avec ces jetons :
 *   {{pk}}     clé primaire auto-incrémentée
 *   {{fk}}     type d'une colonne qui référence une telle clé
 *   {{engine}} options de table MySQL (vide en SQLite)
 *   {{longtext}} texte long (corps des articles) : MEDIUMTEXT en MySQL
 *   {{mysql}}  en tête d'une instruction : jouée en MySQL seulement (index FULLTEXT)
 * Les instructions sont séparées par une ligne contenant seulement « ;; ».
 */
final class Migrator
{
    public function __construct(private PDO $pdo, private string $directory)
    {
    }

    /** @return list<string> migrations pas encore appliquées */
    public function pending(): array
    {
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS migrations (name VARCHAR(190) PRIMARY KEY, applied_at VARCHAR(19) NOT NULL)');
        $done = $this->pdo->query('SELECT name FROM migrations')->fetchAll(PDO::FETCH_COLUMN);
        $files = glob(rtrim($this->directory, '/\\') . '/*.sql') ?: [];
        sort($files, SORT_STRING);

        return array_values(array_diff(array_map(fn ($f) => basename($f, '.sql'), $files), $done));
    }

    /** @return list<string> migrations appliquées pendant cet appel */
    public function migrate(): array
    {
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS migrations (name VARCHAR(190) PRIMARY KEY, applied_at VARCHAR(19) NOT NULL)'
        );
        $done = $this->pdo->query('SELECT name FROM migrations')->fetchAll(PDO::FETCH_COLUMN);
        $files = glob(rtrim($this->directory, '/\\') . '/*.sql') ?: [];
        sort($files, SORT_STRING);

        $applied = [];
        foreach ($files as $file) {
            $name = basename($file, '.sql');
            if (in_array($name, $done, true)) {
                continue;
            }
            foreach ($this->statements((string) file_get_contents($file)) as $sql) {
                try {
                    $this->pdo->exec($sql);
                } catch (\PDOException $e) {
                    throw new RuntimeException("Migration $name : " . $e->getMessage(), 0, $e);
                }
            }
            $stmt = $this->pdo->prepare('INSERT INTO migrations (name, applied_at) VALUES (?, ?)');
            $stmt->execute([$name, gmdate('Y-m-d H:i:s')]);
            $applied[] = $name;
        }

        return $applied;
    }

    /** @return list<string> */
    private function statements(string $source): array
    {
        $mysql = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $source = strtr($source, [
            '{{pk}}' => $mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT',
            '{{engine}}' => $mysql ? 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '',
            '{{fk}}' => $mysql ? 'BIGINT UNSIGNED' : 'INTEGER',
            '{{longtext}}' => $mysql ? 'MEDIUMTEXT' : 'TEXT',
        ]);
        $parts = preg_split('/^\s*;;\s*$/m', $source) ?: [];
        $out = [];
        foreach ($parts as $part) {
            $part = trim(preg_replace('/^\s*--.*$/m', '', $part) ?? '');
            if (str_starts_with($part, '{{mysql}}')) {
                if (!$mysql) {
                    continue;
                }
                $part = trim(substr($part, strlen('{{mysql}}')));
            }
            if ($part !== '') {
                $out[] = $part;
            }
        }

        return $out;
    }
}
