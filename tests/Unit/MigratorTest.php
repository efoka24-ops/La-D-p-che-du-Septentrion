<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Common\Database\Connection;
use App\Common\Database\Migrator;
use App\Kernel;
use PHPUnit\Framework\TestCase;

final class MigratorTest extends TestCase
{
    public function testAppliesEachMigrationOnce(): void
    {
        $pdo = Connection::memory();
        $migrator = new Migrator($pdo, Kernel::ROOT . '/database/migrations');

        $first = $migrator->migrate();
        self::assertContains('0001_socle', $first);
        self::assertSame([], $migrator->migrate());
    }

    public function testSeedsTheEightRoles(): void
    {
        $pdo = Connection::memory();
        (new Migrator($pdo, Kernel::ROOT . '/database/migrations'))->migrate();

        $roles = $pdo->query('SELECT code, family FROM roles ORDER BY id')->fetchAll(\PDO::FETCH_KEY_PAIR);
        self::assertSame([
            'directeur_publication' => 'redaction',
            'redacteur_en_chef' => 'redaction',
            'secretaire_redaction' => 'redaction',
            'journaliste' => 'redaction',
            'contributeur' => 'redaction',
            'moderateur' => 'redaction',
            'administrateur' => 'administration',
            'commercial' => 'commercial',
        ], $roles);
    }

    public function testReportsTheFailingMigration(): void
    {
        $dir = sys_get_temp_dir() . '/dds-mig-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents("$dir/0001_ok.sql", "CREATE TABLE a (id {{pk}}) {{engine}}\n;;\n");
        file_put_contents("$dir/0002_ko.sql", "-- commentaire seul\nCREATE TABLE a (id {{pk}})\n;;\n");

        $pdo = Connection::memory();
        try {
            (new Migrator($pdo, $dir))->migrate();
            self::fail('La migration en double aurait dû échouer');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('0002_ko', $e->getMessage());
        } finally {
            array_map('unlink', glob("$dir/*.sql"));
            rmdir($dir);
        }
        // la première reste enregistrée, la seconde sera rejouée une fois corrigée
        self::assertSame(['0001_ok'], $pdo->query('SELECT name FROM migrations')->fetchAll(\PDO::FETCH_COLUMN));
    }
}
