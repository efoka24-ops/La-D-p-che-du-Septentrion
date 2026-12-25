<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Common\Backup\Backup;
use App\Common\Database\Migrator;
use PDO;
use PHPUnit\Framework\TestCase;

/** T102 : sauvegarde de la base, testée par restauration dans une base vide. */
final class BackupTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/dds-sauvegardes-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
    }

    private function database(): PDO
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        (new Migrator($pdo, dirname(__DIR__, 2) . '/database/migrations'))->migrate();

        return $pdo;
    }

    public function testBackupRestoresIntoAnEmptyDatabase(): void
    {
        $source = $this->database();
        $source->exec("INSERT INTO sections (name_fr, name_en, slug_fr, slug_en, menu_order, created_at) VALUES ('Économie', 'Economy', 'economie', 'economy', 1, '2027-01-01 00:00:00')");
        $source->exec("INSERT INTO users (name, email, phone, password_hash, status, created_at, updated_at) VALUES ('Aïssatou « test »', 'a@exemple.test', NULL, 'x', 'active', '2027-01-01 00:00:00', '2027-01-01 00:00:00')");

        $file = (new Backup($source, $this->dir))->dump(new \DateTimeImmutable('2027-01-02 01:30:00'));
        self::assertFileExists($file);
        self::assertStringEndsWith('.jsonl.gz', $file);

        $target = $this->database();
        $count = (new Backup($target, $this->dir))->restore($file);
        self::assertGreaterThan(0, $count);
        self::assertSame('Economy', $target->query("SELECT name_en FROM sections WHERE slug_fr = 'economie'")->fetchColumn());
        self::assertSame('Aïssatou « test »', $target->query('SELECT name FROM users')->fetchColumn(), 'accents et guillemets intacts');
        foreach (['roles', 'sections', 'users', 'migrations'] as $table) {
            self::assertSame(
                $source->query("SELECT COUNT(*) FROM $table")->fetchColumn(),
                $target->query("SELECT COUNT(*) FROM $table")->fetchColumn(),
                "même nombre de lignes dans $table"
            );
        }
    }

    public function testKeepsOnlyTheLatestBackups(): void
    {
        $backup = new Backup($this->database(), $this->dir, keep: 3);
        for ($d = 1; $d <= 5; $d++) {
            $backup->dump(new \DateTimeImmutable("2027-01-0$d 01:30:00"));
        }
        $files = array_map('basename', glob($this->dir . '/*.jsonl.gz') ?: []);
        sort($files);
        self::assertSame(['dds-20270103-0130.jsonl.gz', 'dds-20270104-0130.jsonl.gz', 'dds-20270105-0130.jsonl.gz'], $files);
    }

    public function testRefusesABackupFromAnotherSchemaVersion(): void
    {
        $source = $this->database();
        $file = (new Backup($source, $this->dir))->dump(new \DateTimeImmutable('2027-01-02 01:30:00'));
        $target = $this->database();
        $target->exec("DELETE FROM migrations WHERE name = (SELECT MAX(name) FROM migrations)");

        $this->expectException(\RuntimeException::class);
        (new Backup($target, $this->dir))->restore($file);
    }
}
