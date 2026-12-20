<?php

declare(strict_types=1);

namespace TradingBot\Support;

use PDO;
use RuntimeException;

final class Application
{
    private static ?self $instance = null;

    private ?PDO $pdo = null;

    private ?Container $services = null;

    private function __construct(
        private readonly string $root,
        private readonly Config $config,
        private readonly Logger $logger,
    ) {
    }

    public static function boot(?string $root = null): self
    {
        if (self::$instance instanceof self) {
            return self::$instance;
        }

        $root = $root ?? dirname(__DIR__, 2);

        if (!is_dir($root)) {
            throw new RuntimeException('Application root directory is invalid.');
        }

        Env::load($root . DIRECTORY_SEPARATOR . '.env');

        $config = new Config(require $root . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'config.php');
        AppTime::configureFromString((string) $config->get('app.day_reset_time', '00:00'));
        $logger = new Logger(
            $root . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs',
            (bool) $config->get('app.debug', false)
        );

        self::$instance = new self($root, $config, $logger);

        return self::$instance;
    }

    public static function reset(): void
    {
        if (self::$instance instanceof self) {
            self::$instance->disconnect();
        }

        self::$instance = null;
    }

    public function services(): Container
    {
        return $this->services ??= new Container($this);
    }

    public function root(): string
    {
        return $this->root;
    }

    public function config(): Config
    {
        return $this->config;
    }

    public function logger(): Logger
    {
        return $this->logger;
    }

    public function db(): PDO
    {
        if ($this->pdo instanceof PDO) {
            return $this->pdo;
        }

        $this->pdo = Database::connect(
            require $this->root . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php'
        );

        return $this->pdo;
    }

    public function disconnect(): void
    {
        $this->services = null;
        $this->pdo = null;
    }

    /**
     * Acquire a file lock before constructing DB-backed services so overlapping
     * cron starts do not open MySQL connections on shared hosts.
     */
    public function runLockedCron(string $lockName, int $ttlSeconds, callable $runner): int
    {
        $lock = $this->services()->cronLock();
        if (!$lock->acquire($lockName, $ttlSeconds)) {
            echo '[' . AppTime::now() . '] ' . $lockName . ' already running' . PHP_EOL;

            return 0;
        }

        try {
            $runner($this);

            return 0;
        } finally {
            $lock->release($lockName);
            $this->disconnect();
        }
    }
}
