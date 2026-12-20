<?php

declare(strict_types=1);

namespace TradingBot\Tests\Support;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use TradingBot\Support\Database;

final class DatabaseTest extends TestCase
{
    public function testDsnIsBuiltFromConfig(): void
    {
        $dsn = Database::dsn([
            'host' => '127.0.0.1',
            'port' => 3306,
            'database' => 'trading_bot',
            'charset' => 'utf8mb4',
        ]);

        $this->assertSame('mysql:host=127.0.0.1;port=3306;dbname=trading_bot;charset=utf8mb4', $dsn);
    }

    public function testConnectRejectsMissingCredentials(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Database::connect([
            'host' => '127.0.0.1',
            'database' => 'trading_bot',
            'username' => '',
            'password' => '',
        ]);
    }
}
