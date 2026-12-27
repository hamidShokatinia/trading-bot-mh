<?php

declare(strict_types=1);

namespace TradingBot\Tests\Support;

use PHPUnit\Framework\TestCase;
use TradingBot\Support\Env;

final class EnvTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'trading-bot-env-' . uniqid('', true) . '.env';
        unset($_ENV['TB_TEST_A'], $_SERVER['TB_TEST_A'], $_ENV['TB_TEST_B'], $_SERVER['TB_TEST_B']);
        putenv('TB_TEST_A');
        putenv('TB_TEST_B');
    }

    protected function tearDown(): void
    {
        unset($_ENV['TB_TEST_A'], $_SERVER['TB_TEST_A'], $_ENV['TB_TEST_B'], $_SERVER['TB_TEST_B']);
        putenv('TB_TEST_A');
        putenv('TB_TEST_B');

        if (is_file($this->file)) {
            unlink($this->file);
        }
    }

    public function testLoadParsesQuotedAndCommentedValues(): void
    {
        file_put_contents(
            $this->file,
            "TB_TEST_A=hello\nTB_TEST_B=\"quoted value\" # comment\n# ignored=1\n"
        );

        Env::load($this->file);

        $this->assertSame('hello', $_ENV['TB_TEST_A']);
        $this->assertSame('quoted value', $_ENV['TB_TEST_B']);
    }

    public function testLoadDoesNotOverrideExistingValues(): void
    {
        $_ENV['TB_TEST_A'] = 'existing';
        file_put_contents($this->file, "TB_TEST_A=new\n");

        Env::load($this->file);

        $this->assertSame('existing', $_ENV['TB_TEST_A']);
    }

    public function testLoadFillsEmptyServerValues(): void
    {
        $_SERVER['TB_TEST_A'] = '';
        file_put_contents($this->file, "TB_TEST_A=fromfile\n");

        Env::load($this->file);

        $this->assertSame('fromfile', $_ENV['TB_TEST_A']);
    }

    public function testLoadFillsEmptyEnvValues(): void
    {
        $_ENV['TB_TEST_A'] = '';
        file_put_contents($this->file, "TB_TEST_A=fromfile\n");

        Env::load($this->file);

        $this->assertSame('fromfile', $_ENV['TB_TEST_A']);
    }
}
