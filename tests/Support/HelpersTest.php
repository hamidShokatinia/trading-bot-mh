<?php

declare(strict_types=1);

namespace TradingBot\Tests\Support;

use PHPUnit\Framework\TestCase;
use TradingBot\Support\Helpers;

final class HelpersTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($_ENV['TEST_HELPER_KEY'], $_SERVER['TEST_HELPER_KEY']);
        putenv('TEST_HELPER_KEY');
    }

    public function testEnvReturnsDefaultWhenMissing(): void
    {
        $this->assertSame('fallback', Helpers::env('TEST_HELPER_KEY', 'fallback'));
    }

    public function testEnvReadsValue(): void
    {
        $_ENV['TEST_HELPER_KEY'] = 'btc';

        $this->assertSame('btc', Helpers::envString('TEST_HELPER_KEY'));
    }

    public function testEnvStringFallsBackWhenEmpty(): void
    {
        $_ENV['TEST_HELPER_KEY'] = '';

        $this->assertSame('legacy', Helpers::envString('TEST_HELPER_KEY', 'legacy'));
    }

    public function testEnvSkipsEmptyEnvAndReadsServerValue(): void
    {
        $_ENV['TEST_HELPER_KEY'] = '';
        $_SERVER['TEST_HELPER_KEY'] = 'from-server';

        $this->assertSame('from-server', Helpers::envString('TEST_HELPER_KEY'));
    }

    public function testEnvBoolParsesTruthyValues(): void
    {
        $_ENV['TEST_HELPER_KEY'] = 'true';

        $this->assertTrue(Helpers::envBool('TEST_HELPER_KEY'));
    }

    public function testEnvBoolParsesFalsyValues(): void
    {
        $_ENV['TEST_HELPER_KEY'] = 'off';

        $this->assertFalse(Helpers::envBool('TEST_HELPER_KEY', true));
    }

    public function testEnvIntAndFloat(): void
    {
        $_ENV['TEST_HELPER_KEY'] = '10';

        $this->assertSame(10, Helpers::envInt('TEST_HELPER_KEY'));

        $_ENV['TEST_HELPER_KEY'] = '1.5';

        $this->assertSame(1.5, Helpers::envFloat('TEST_HELPER_KEY'));
    }

    public function testEnvListSplitsCommaSeparatedValues(): void
    {
        $_ENV['TEST_HELPER_KEY'] = 'BTCUSDT, ETHUSDT, ,SOLUSDT';

        $this->assertSame(['BTCUSDT', 'ETHUSDT', 'SOLUSDT'], Helpers::envList('TEST_HELPER_KEY'));
    }
}
