<?php

declare(strict_types=1);

namespace TradingBot\Data;

use TradingBot\Exchange\ToobitSymbol;
use TradingBot\Support\Config;
use TradingBot\Support\Logger;
use Throwable;

/**
 * Multi-symbol Toobit public quote WebSocket (realtimes topic).
 */
final class ToobitQuoteWebsocket
{
    public function __construct(
        private readonly Config $config,
        private readonly Logger $logger,
    ) {
    }

    /**
     * @param list<string> $spotSymbols e.g. BTCUSDT
     * @param callable(string $spotSymbol, float $price): void $onTick
     * @param callable(): void|null $onIdle called on select timeout / idle wake
     * @param callable(): bool|null $shouldContinue return false to end listen early
     */
    public function listen(
        array $spotSymbols,
        float $deadlineUnix,
        callable $onTick,
        ?callable $onIdle = null,
        ?callable $shouldContinue = null
    ): void {
        $spotSymbols = array_values(array_unique(array_filter(array_map(
            static fn (mixed $s): string => strtoupper(trim((string) $s)),
            $spotSymbols
        ), static fn (string $s): bool => $s !== '')));

        if ($spotSymbols === []) {
            return;
        }

        $url = trim((string) $this->config->get(
            'market.websocket_url',
            'wss://stream.toobit.com/quote/ws/v1'
        ));
        if ($url === '') {
            $url = 'wss://stream.toobit.com/quote/ws/v1';
        }

        $streamBySpot = [];
        $spotByStream = [];
        foreach ($spotSymbols as $spot) {
            $stream = ToobitSymbol::toFutures($spot);
            $streamBySpot[$spot] = $stream;
            $spotByStream[$stream] = $spot;
        }

        $socket = null;

        try {
            $socket = $this->connect($url);
            foreach ($streamBySpot as $stream) {
                $this->sendText($socket, json_encode([
                    'symbol' => $stream,
                    'topic' => 'realtimes',
                    'event' => 'sub',
                    'params' => [
                        'binary' => false,
                    ],
                ], JSON_UNESCAPED_SLASHES) ?: '{}');
            }

            $this->logger->event('Open position WebSocket subscribed', [
                'label' => 'open_position_ws',
                'symbols' => $spotSymbols,
                'url' => $url,
            ]);

            $buffer = '';
            while (microtime(true) < $deadlineUnix) {
                if ($shouldContinue !== null && !$shouldContinue()) {
                    break;
                }

                $remaining = $deadlineUnix - microtime(true);
                if ($remaining <= 0) {
                    break;
                }

                $read = [$socket];
                $write = null;
                $except = null;
                $sec = max(0, (int) floor(min($remaining, 1.0)));
                $usec = (int) max(0, ((min($remaining, 1.0) - $sec) * 1_000_000));
                $selected = @stream_select($read, $write, $except, $sec, $usec);
                if ($selected === false) {
                    throw new \RuntimeException('stream_select failed during open-position WebSocket.');
                }
                if ($selected === 0) {
                    if ($onIdle !== null) {
                        $onIdle();
                    }
                    continue;
                }

                $chunk = fread($socket, 8192);
                if ($chunk === false || $chunk === '') {
                    if (feof($socket)) {
                        throw new \RuntimeException('WebSocket closed by remote host.');
                    }
                    continue;
                }

                $buffer .= $chunk;
                while ($buffer !== '') {
                    $frame = $this->consumeFrame($buffer);
                    if ($frame === null) {
                        break;
                    }

                    if ($frame['opcode'] === 0x8) {
                        throw new \RuntimeException('WebSocket close frame received.');
                    }
                    if ($frame['opcode'] === 0x9) {
                        $this->sendFrame($socket, 0xA, $frame['payload']);
                        continue;
                    }
                    if ($frame['opcode'] !== 0x1 && $frame['opcode'] !== 0x0) {
                        continue;
                    }

                    foreach ($this->extractTicks($frame['payload'], $spotByStream) as [$spot, $price]) {
                        $onTick($spot, $price);
                        if ($shouldContinue !== null && !$shouldContinue()) {
                            break 3;
                        }
                    }
                }

                if ($onIdle !== null) {
                    $onIdle();
                }
            }
        } catch (Throwable $exception) {
            $this->logger->exception('Open position WebSocket failed', $exception, [
                'label' => 'open_position_ws',
                'symbols' => $spotSymbols,
                'url' => $url,
            ]);
            throw $exception;
        } finally {
            if (is_resource($socket)) {
                fclose($socket);
            }
        }
    }

    /**
     * @param array<string, string> $spotByStream
     * @return list<array{0: string, 1: float}>
     */
    private function extractTicks(string $payload, array $spotByStream): array
    {
        $decoded = json_decode($payload, true);
        if (!is_array($decoded)) {
            return [];
        }

        $rows = [];
        if (isset($decoded['data']) && is_array($decoded['data'])) {
            if (array_is_list($decoded['data'])) {
                foreach ($decoded['data'] as $row) {
                    if (is_array($row)) {
                        $rows[] = $row;
                    }
                }
            } else {
                $rows[] = $decoded['data'];
            }
        }
        $rows[] = $decoded;

        $out = [];
        foreach ($rows as $row) {
            $price = null;
            foreach (['c', 'p', 'price', 'lastPrice', 'markPrice'] as $key) {
                if (isset($row[$key]) && is_numeric($row[$key])) {
                    $price = (float) $row[$key];
                    break;
                }
            }
            if ($price === null || $price <= 0.0) {
                continue;
            }

            $stream = '';
            foreach (['s', 'symbol', 'S'] as $key) {
                if (isset($row[$key]) && is_string($row[$key]) && $row[$key] !== '') {
                    $stream = strtoupper(trim($row[$key]));
                    break;
                }
            }
            if ($stream === '' && isset($decoded['symbol']) && is_string($decoded['symbol'])) {
                $stream = strtoupper(trim($decoded['symbol']));
            }
            if ($stream === '') {
                continue;
            }

            $spot = $spotByStream[$stream] ?? ToobitSymbol::toSpot($stream);
            $out[] = [$spot, $price];
        }

        return $out;
    }

    /**
     * @return resource
     */
    private function connect(string $url)
    {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host'])) {
            throw new \InvalidArgumentException('Invalid WebSocket URL: ' . $url);
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? 'wss'));
        $host = (string) $parts['host'];
        $port = (int) ($parts['port'] ?? ($scheme === 'wss' ? 443 : 80));
        $path = (string) ($parts['path'] ?? '/');
        if ($path === '') {
            $path = '/';
        }
        if (!empty($parts['query'])) {
            $path .= '?' . $parts['query'];
        }

        $remote = ($scheme === 'wss' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $errno = 0;
        $errstr = '';
        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'peer_name' => $host,
            ],
        ]);
        $socket = @stream_socket_client(
            $remote,
            $errno,
            $errstr,
            15,
            STREAM_CLIENT_CONNECT,
            $context
        );
        if (!is_resource($socket)) {
            throw new \RuntimeException('WebSocket TCP connect failed: ' . $errstr . ' (' . $errno . ')');
        }

        stream_set_timeout($socket, 15);
        $key = base64_encode(random_bytes(16));
        $request = "GET {$path} HTTP/1.1\r\n"
            . "Host: {$host}\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . "Sec-WebSocket-Key: {$key}\r\n"
            . "Sec-WebSocket-Version: 13\r\n"
            . "\r\n";
        $written = fwrite($socket, $request);
        if ($written === false) {
            fclose($socket);
            throw new \RuntimeException('WebSocket handshake write failed.');
        }

        $response = '';
        while (!str_contains($response, "\r\n\r\n")) {
            $line = fgets($socket, 2048);
            if ($line === false) {
                fclose($socket);
                throw new \RuntimeException('WebSocket handshake read failed.');
            }
            $response .= $line;
            if (strlen($response) > 16384) {
                fclose($socket);
                throw new \RuntimeException('WebSocket handshake response too large.');
            }
        }

        if (!preg_match('/^HTTP\/\d\.\d\s+101\b/i', $response)) {
            fclose($socket);
            throw new \RuntimeException('WebSocket upgrade rejected: ' . trim(strtok($response, "\r\n") ?: 'unknown'));
        }

        $expected = base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
        if (!preg_match('/Sec-WebSocket-Accept:\s*(\S+)/i', $response, $matches)) {
            fclose($socket);
            throw new \RuntimeException('WebSocket Accept header missing.');
        }
        if (!hash_equals($expected, trim($matches[1]))) {
            fclose($socket);
            throw new \RuntimeException('WebSocket Accept header mismatch.');
        }

        stream_set_timeout($socket, 1);
        stream_set_blocking($socket, true);

        return $socket;
    }

    /**
     * @param resource $socket
     */
    private function sendText($socket, string $payload): void
    {
        $this->sendFrame($socket, 0x1, $payload);
    }

    /**
     * @param resource $socket
     */
    private function sendFrame($socket, int $opcode, string $payload): void
    {
        $len = strlen($payload);
        $header = chr(0x80 | ($opcode & 0x0F));
        if ($len < 126) {
            $header .= chr(0x80 | $len);
        } elseif ($len <= 0xFFFF) {
            $header .= chr(0x80 | 126) . pack('n', $len);
        } else {
            $header .= chr(0x80 | 127) . pack('J', $len);
        }

        $mask = random_bytes(4);
        $masked = '';
        for ($i = 0; $i < $len; $i++) {
            $masked .= $payload[$i] ^ $mask[$i % 4];
        }

        $written = fwrite($socket, $header . $mask . $masked);
        if ($written === false) {
            throw new \RuntimeException('WebSocket frame write failed.');
        }
    }

    /**
     * @return array{opcode: int, payload: string}|null
     */
    private function consumeFrame(string &$buffer): ?array
    {
        $size = strlen($buffer);
        if ($size < 2) {
            return null;
        }

        $b1 = ord($buffer[0]);
        $b2 = ord($buffer[1]);
        $opcode = $b1 & 0x0F;
        $masked = ($b2 & 0x80) !== 0;
        $len = $b2 & 0x7F;
        $offset = 2;

        if ($len === 126) {
            if ($size < 4) {
                return null;
            }
            $len = unpack('n', substr($buffer, 2, 2))[1];
            $offset = 4;
        } elseif ($len === 127) {
            if ($size < 10) {
                return null;
            }
            $len = unpack('J', substr($buffer, 2, 8))[1];
            $offset = 10;
        }

        $maskLen = $masked ? 4 : 0;
        $total = $offset + $maskLen + $len;
        if ($size < $total) {
            return null;
        }

        $mask = $masked ? substr($buffer, $offset, 4) : '';
        $payload = substr($buffer, $offset + $maskLen, $len);
        if ($masked) {
            $unmasked = '';
            for ($i = 0; $i < $len; $i++) {
                $unmasked .= $payload[$i] ^ $mask[$i % 4];
            }
            $payload = $unmasked;
        }

        $buffer = substr($buffer, $total);

        return [
            'opcode' => $opcode,
            'payload' => $payload,
        ];
    }
}
