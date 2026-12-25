<?php

declare(strict_types=1);

namespace App\Common\Database;

use App\Common\Config;
use PDO;

final class Connection
{
    public static function fromConfig(Config $config): PDO
    {
        $driver = $config->get('DB_DRIVER', 'mysql');
        if ($driver === 'sqlite') {
            $pdo = new PDO('sqlite:' . $config->get('DB_NAME', ':memory:'));
            $pdo->exec('PRAGMA foreign_keys = ON');
        } else {
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                $config->get('DB_HOST', 'localhost'),
                $config->int('DB_PORT', 3306),
                $config->get('DB_NAME'),
            );
            $pdo = new PDO($dsn, $config->get('DB_USER'), $config->get('DB_PASSWORD'));
            $pdo->exec("SET time_zone = '+00:00'");
        }
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        return $pdo;
    }

    public static function memory(): PDO
    {
        return self::fromConfig(new Config(['DB_DRIVER' => 'sqlite', 'DB_NAME' => ':memory:']));
    }
}
