<?php

declare(strict_types=1);

namespace App\Common\Backup;

use PDO;

/**
 * Sauvegarde de la base (T102), sans mysqldump (exec est coupé chez Camoo) : chaque table est écrite
 * ligne par ligne en JSON dans un fichier compressé, hors du dossier web (storage/sauvegardes).
 * La restauration se fait dans une base au même niveau de migrations : tables vidées puis remplies.
 * Les images (storage/media) sont couvertes par les sauvegardes de fichiers de l'hébergeur.
 */
final class Backup
{
    private const PREFIX = 'dds-';

    public function __construct(private PDO $pdo, private string $dir, private int $keep = 14)
    {
    }

    /** @return string chemin du fichier écrit */
    public function dump(?\DateTimeImmutable $at = null): string
    {
        $at ??= new \DateTimeImmutable('now', new \DateTimeZone('Africa/Douala'));
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0750, true) && !is_dir($this->dir)) {
            throw new \RuntimeException("Dossier de sauvegarde impossible à créer : {$this->dir}");
        }
        $file = $this->dir . '/' . self::PREFIX . $at->format('Ymd-Hi') . '.jsonl.gz';
        $tmp = $file . '.partiel';
        $gz = gzopen($tmp, 'wb6') ?: throw new \RuntimeException("Écriture impossible : $tmp");
        try {
            gzwrite($gz, $this->line(['meta' => ['at' => $at->format(DATE_ATOM), 'migrations' => $this->migrations(), 'tables' => $this->tables()]]));
            foreach ($this->tables() as $table) {
                $stmt = $this->pdo->query("SELECT * FROM $table");
                while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                    gzwrite($gz, $this->line(['t' => $table, 'r' => $row]));
                }
            }
        } finally {
            gzclose($gz);
        }
        rename($tmp, $file);
        $this->prune();

        return $file;
    }

    /** @return int lignes restaurées */
    public function restore(string $file): int
    {
        $gz = gzopen($file, 'rb') ?: throw new \RuntimeException("Lecture impossible : $file");
        $mysql = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $count = 0;
        $statements = [];
        try {
            $meta = json_decode((string) gzgets($gz), true)['meta'] ?? throw new \RuntimeException('Fichier de sauvegarde illisible.');
            if ($meta['migrations'] !== $this->migrations()) {
                throw new \RuntimeException('La base cible n’est pas au même niveau de migrations que la sauvegarde : migrez-la d’abord.');
            }
            $mysql ? $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0') : $this->pdo->exec('PRAGMA foreign_keys = OFF');
            $this->pdo->beginTransaction();
            foreach ($meta['tables'] as $table) {
                $this->pdo->exec('DELETE FROM ' . $this->identifier($table));
            }
            while (($line = gzgets($gz)) !== false) {
                $item = json_decode($line, true);
                if (!is_array($item) || !isset($item['t'], $item['r'])) {
                    continue;
                }
                $table = $this->identifier((string) $item['t']);
                $columns = array_map(fn ($c) => $this->identifier((string) $c), array_keys($item['r']));
                $key = $table . ':' . implode(',', $columns);
                $statements[$key] ??= $this->pdo->prepare("INSERT INTO $table (" . implode(', ', $columns) . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')');
                $statements[$key]->execute(array_values($item['r']));
                $count++;
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        } finally {
            gzclose($gz);
            $mysql ? $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1') : $this->pdo->exec('PRAGMA foreign_keys = ON');
        }

        return $count;
    }

    /** @return list<string> */
    public function files(): array
    {
        $files = glob($this->dir . '/' . self::PREFIX . '*.jsonl.gz') ?: [];
        sort($files);

        return $files;
    }

    private function prune(): void
    {
        $files = $this->files();
        foreach (array_slice($files, 0, max(0, count($files) - $this->keep)) as $old) {
            @unlink($old);
        }
    }

    /** @return list<string> */
    private function tables(): array
    {
        $sql = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME"
            : "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name";

        return array_map(fn ($t) => $this->identifier((string) $t), $this->pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return list<string> */
    private function migrations(): array
    {
        return array_map('strval', $this->pdo->query('SELECT name FROM migrations ORDER BY name')->fetchAll(PDO::FETCH_COLUMN));
    }

    private function identifier(string $name): string
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $name)) {
            throw new \RuntimeException("Nom de table ou de colonne refusé : $name");
        }

        return $name;
    }

    /** @param array<string, mixed> $data */
    private function line(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n";
    }
}
