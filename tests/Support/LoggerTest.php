<?php

declare(strict_types=1);

namespace TradingBot\Tests\Support;

use PHPUnit\Framework\TestCase;
use TradingBot\Support\Logger;

final class LoggerTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'trading-bot-logs-' . uniqid('', true);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->directory)) {
            return;
        }

        foreach (glob($this->directory . DIRECTORY_SEPARATOR . '*.log') ?: [] as $file) {
            unlink($file);
        }

        rmdir($this->directory);
    }

    public function testWritesStructuredLogLine(): void
    {
        $logger = new Logger($this->directory, true);
        $logger->info('Market scan started', ['symbol' => 'BTCUSDT']);

        $contents = file_get_contents($logger->path());
        $this->assertNotFalse($contents);

        $record = json_decode(trim($contents), true);
        $this->assertIsArray($record);
        $this->assertSame('INFO', $record['level']);
        $this->assertSame('Market scan started', $record['message']);
        $this->assertSame('BTCUSDT', $record['context']['symbol']);
    }

    public function testBookWritesSeparateFile(): void
    {
        $logger = new Logger($this->directory, true);
        $logger->withBook('live', static function () use ($logger): void {
            $logger->info('Live scan', ['symbol' => 'BTCUSDT']);
        });
        $logger->withBook('paper', static function () use ($logger): void {
            $logger->info('Paper scan', ['symbol' => 'ETHUSDT']);
        });
        $logger->info('Shared event');

        $livePath = $this->directory . DIRECTORY_SEPARATOR . 'live-' . date('Y-m-d') . '.log';
        $paperPath = $this->directory . DIRECTORY_SEPARATOR . 'paper-' . date('Y-m-d') . '.log';
        $this->assertFileExists($livePath);
        $this->assertFileExists($paperPath);
        $this->assertFileExists($logger->path());
        $this->assertStringContainsString('Live scan', (string) file_get_contents($livePath));
        $this->assertStringContainsString('Paper scan', (string) file_get_contents($paperPath));
        $this->assertStringContainsString('Shared event', (string) file_get_contents($logger->path()));
    }

    public function testRedactsSecrets(): void
    {
        $logger = new Logger($this->directory, true);
        $logger->error('Telegram error', ['bot_token' => 'secret-value', 'password' => 'hidden']);

        $contents = file_get_contents($logger->path());
        $this->assertNotFalse($contents);
        $this->assertStringNotContainsString('secret-value', $contents);
        $this->assertStringNotContainsString('hidden', $contents);

        $record = json_decode(trim($contents), true);
        $this->assertSame('[redacted]', $record['context']['bot_token']);
        $this->assertSame('[redacted]', $record['context']['password']);
    }

    public function testDebugIsSkippedWhenDisabled(): void
    {
        $logger = new Logger($this->directory, false);
        $logger->debug('Should not appear');

        $this->assertFileDoesNotExist($logger->path());
    }
}
