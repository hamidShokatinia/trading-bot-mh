<?php

declare(strict_types=1);

namespace TradingBot\Tests\Support;

use PHPUnit\Framework\TestCase;
use TradingBot\Support\Config;

final class ConfigTest extends TestCase
{
    public function testGetSupportsDotNotation(): void
    {
        $config = new Config([
            'trading' => [
                'default_leverage' => 10,
            ],
        ]);

        $this->assertSame(10, $config->get('trading.default_leverage'));
        $this->assertTrue($config->has('trading.default_leverage'));
        $this->assertFalse($config->has('trading.missing'));
        $this->assertSame(5, $config->get('trading.missing', 5));
    }

    public function testAllReturnsItems(): void
    {
        $items = ['app' => ['env' => 'local']];
        $config = new Config($items);

        $this->assertSame($items, $config->all());
    }
}
