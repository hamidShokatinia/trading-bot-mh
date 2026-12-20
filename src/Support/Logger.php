<?php

declare(strict_types=1);

namespace TradingBot\Support;

use DateTimeImmutable;
use RuntimeException;
use Throwable;

final class Logger
{
    private const REDACT_KEYS = [
        'password',
        'token',
        'secret',
        'api_key',
        'apikey',
        'puter_token',
        'auth_token',
        'authorization',
        'bot_token',
        'db_password',
    ];

    /** @var (callable(): bool)|null */
    private $muteInfoWarning = null;

    private ?string $book = null;

    public function __construct(
        private readonly string $directory,
        private readonly bool $debug = false,
        private readonly string $channel = 'app',
    ) {
        $this->ensureDirectory();
    }

    public function book(): ?string
    {
        return $this->book;
    }

    public function setBook(?string $book): void
    {
        $normalized = strtolower(trim((string) $book));
        if ($normalized === 'sim') {
            $normalized = 'paper';
        }

        $this->book = in_array($normalized, ['live', 'paper'], true) ? $normalized : null;
    }

    public function withBook(?string $book, callable $callback): mixed
    {
        $previous = $this->book;
        $this->setBook($book);
        try {
            return $callback();
        } finally {
            $this->book = $previous;
        }
    }

    /**
     * When the callback returns true, INFO and WARNING are not written to disk.
     * ERROR and event() always write.
     *
     * @param (callable(): bool)|null $callback
     */
    public function muteInfoWarningWhen(?callable $callback): void
    {
        $this->muteInfoWarning = $callback;
    }

    public function debug(string $message, array $context = []): void
    {
        if (!$this->debug) {
            return;
        }

        $this->write('DEBUG', $message, $context);
    }

    public function info(string $message, array $context = []): void
    {
        if ($this->shouldMuteInfoWarning()) {
            return;
        }

        $this->write('INFO', $message, $context);
    }

    public function warning(string $message, array $context = []): void
    {
        if ($this->shouldMuteInfoWarning()) {
            return;
        }

        $this->write('WARNING', $message, $context);
    }

    /** Always-on INFO for essential lifecycle events (open/close), even when caps mute routine logs. */
    public function event(string $message, array $context = []): void
    {
        $this->write('INFO', $message, $context);
    }

    public function error(string $message, array $context = []): void
    {
        $this->write('ERROR', $message, $context);
    }

    public function exception(string $message, Throwable $exception, array $context = []): void
    {
        $context['exception'] = $exception::class;
        $context['exception_message'] = $exception->getMessage();
        $context['file'] = $exception->getFile();
        $context['line'] = $exception->getLine();

        $this->error($message, $context);
    }

    public function isWritable(): bool
    {
        return is_dir($this->directory) && is_writable($this->directory);
    }

    public function path(): string
    {
        return $this->filePath($this->book ?? $this->channel);
    }

    private function filePath(string $channel): string
    {
        return $this->directory . DIRECTORY_SEPARATOR . $channel . '-' . date('Y-m-d') . '.log';
    }

    private function resolveBook(array $context): ?string
    {
        if ($this->book !== null) {
            return $this->book;
        }

        $fromContext = strtolower(trim((string) ($context['book'] ?? $context['mode'] ?? '')));
        if ($fromContext === 'sim') {
            $fromContext = 'paper';
        }

        return in_array($fromContext, ['live', 'paper'], true) ? $fromContext : null;
    }

    private function shouldMuteInfoWarning(): bool
    {
        if ($this->muteInfoWarning === null) {
            return false;
        }

        try {
            return (bool) ($this->muteInfoWarning)();
        } catch (Throwable) {
            return false;
        }
    }

    private function write(string $level, string $message, array $context): void
    {
        $book = $this->resolveBook($context);
        if ($book !== null && !isset($context['book'])) {
            $context['book'] = $book;
        }

        $record = [
            'ts' => AppTime::now(),
            'level' => $level,
            'message' => $message,
            'context' => $this->sanitize($context),
        ];

        $line = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if ($line === false) {
            $line = sprintf(
                '{"ts":"%s","level":"%s","message":"%s","context":{}}',
                $record['ts'],
                $level,
                addslashes($message)
            );
        }

        $written = @file_put_contents(
            $this->filePath($book ?? $this->channel),
            $line . PHP_EOL,
            FILE_APPEND | LOCK_EX
        );

        if ($written === false) {
            throw new RuntimeException('Unable to write application log.');
        }
    }

    private function sanitize(array $context): array
    {
        $clean = [];

        foreach ($context as $key => $value) {
            $normalizedKey = strtolower((string) $key);

            if ($this->shouldRedact($normalizedKey)) {
                $clean[$key] = '[redacted]';
                continue;
            }

            if (is_array($value)) {
                $clean[$key] = $this->sanitize($value);
                continue;
            }

            if (is_scalar($value) || $value === null) {
                $clean[$key] = $value;
                continue;
            }

            $clean[$key] = get_debug_type($value);
        }

        return $clean;
    }

    private function shouldRedact(string $key): bool
    {
        foreach (self::REDACT_KEYS as $needle) {
            if ($key === $needle || str_contains($key, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function ensureDirectory(): void
    {
        if (is_dir($this->directory)) {
            return;
        }

        if (!mkdir($this->directory, 0755, true) && !is_dir($this->directory)) {
            throw new RuntimeException('Unable to create log directory: ' . $this->directory);
        }
    }
}
