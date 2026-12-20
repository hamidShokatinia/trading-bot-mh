<?php

declare(strict_types=1);

namespace TradingBot\Tests\Strategies;

use PHPUnit\Framework\TestCase;

final class MartingaleStrategyPhpUnitTest extends TestCase
{
    public function testMartingaleSuite(): void
    {
        MartingaleStrategyTest::run(function (bool $condition, string $message): void {
            $this->assertTrue($condition, $message);
        });
    }
}
