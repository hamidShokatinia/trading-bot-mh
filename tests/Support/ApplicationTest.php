<?php

declare(strict_types=1);

namespace TradingBot\Tests\Support;

use PHPUnit\Framework\TestCase;
use TradingBot\Support\Application;

final class ApplicationTest extends TestCase
{
    protected function tearDown(): void
    {
        Application::reset();
    }

    public function testBootLoadsConfigurationWithoutDatabase(): void
    {
        $app = Application::boot(dirname(__DIR__, 2));

        $this->assertNotSame('', $app->config()->get('app.env'));
        $this->assertContains($app->config()->get('market.provider'), ['toobit', 'binance']);
        $this->assertContains('BTCUSDT', $app->config()->get('market.symbols'));
        $this->assertTrue($app->logger()->isWritable());
        $this->assertSame($app, Application::boot(dirname(__DIR__, 2)));
    }
}
