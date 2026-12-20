<?php

declare(strict_types=1);

namespace TradingBot\Data;

final class Candle
{
    public function __construct(
        public readonly int $openTime,
        public readonly float $open,
        public readonly float $high,
        public readonly float $low,
        public readonly float $close,
        public readonly float $volume,
        public readonly int $closeTime,
    ) {
    }

    public static function fromKline(array $row): self
    {
        if (isset($row['t'], $row['o'], $row['h'], $row['l'], $row['c'])) {
            $openTime = (int) $row['t'];
            $closeTime = isset($row['T']) ? (int) $row['T'] : $openTime;

            return new self(
                $openTime,
                (float) $row['o'],
                (float) $row['h'],
                (float) $row['l'],
                (float) $row['c'],
                isset($row['v']) ? (float) $row['v'] : 0.0,
                $closeTime > $openTime ? $closeTime : $openTime
            );
        }

        if (!isset($row[0], $row[1], $row[2], $row[3], $row[4])) {
            throw new \InvalidArgumentException('Malformed candle payload.');
        }

        $openTime = (int) $row[0];
        $closeTime = isset($row[6]) ? (int) $row[6] : $openTime;

        return new self(
            $openTime,
            (float) $row[1],
            (float) $row[2],
            (float) $row[3],
            (float) $row[4],
            isset($row[5]) ? (float) $row[5] : 0.0,
            $closeTime > $openTime ? $closeTime : $openTime
        );
    }

    public static function fromBinance(array $row): self
    {
        return self::fromKline($row);
    }

    public function toArray(): array
    {
        return [
            'open_time' => $this->openTime,
            'open' => $this->open,
            'high' => $this->high,
            'low' => $this->low,
            'close' => $this->close,
            'volume' => $this->volume,
            'close_time' => $this->closeTime,
        ];
    }

    public static function fromArray(array $row): self
    {
        return new self(
            (int) $row['open_time'],
            (float) $row['open'],
            (float) $row['high'],
            (float) $row['low'],
            (float) $row['close'],
            (float) $row['volume'],
            (int) $row['close_time'],
        );
    }
}
