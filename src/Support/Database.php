<?php

declare(strict_types=1);

namespace TradingBot\Support;

use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;

final class Database
{
    public static function connect(array $config, int $attempts = 3): PDO
    {
        self::validate($config);

        $attempts = max(1, $attempts);
        $last = null;

        for ($i = 1; $i <= $attempts; $i++) {
            try {
                $pdo = new PDO(
                    self::dsn($config),
                    (string) $config['username'],
                    (string) $config['password'],
                    [
                        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                        PDO::ATTR_EMULATE_PREPARES => false,
                        PDO::ATTR_TIMEOUT => 5,
                        PDO::ATTR_PERSISTENT => false,
                        PDO::MYSQL_ATTR_INIT_COMMAND => 'SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci',
                    ]
                );
                $pdo->exec("SET time_zone = '+03:30'");

                return $pdo;
            } catch (PDOException $exception) {
                $last = $exception;
                if (!self::isTooManyConnections($exception) || $i >= $attempts) {
                    break;
                }
                usleep(250000 * $i);
            }
        }

        throw new RuntimeException('Database connection failed.', 0, $last);
    }

    public static function dsn(array $config): string
    {
        $host = (string) ($config['host'] ?? '127.0.0.1');
        $port = (int) ($config['port'] ?? 3306);
        $database = (string) ($config['database'] ?? '');
        $charset = (string) ($config['charset'] ?? 'utf8mb4');

        return sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $host,
            $port,
            $database,
            $charset
        );
    }

    public static function isTooManyConnections(PDOException $exception): bool
    {
        $code = (string) $exception->getCode();
        $message = $exception->getMessage();

        return $code === '1040'
            || str_contains($message, '1040')
            || str_contains($message, 'Too many connections');
    }

    private static function validate(array $config): void
    {
        foreach (['host', 'database', 'username'] as $field) {
            if (!isset($config[$field]) || trim((string) $config[$field]) === '') {
                throw new InvalidArgumentException('Database configuration is missing: ' . $field);
            }
        }
    }
}
