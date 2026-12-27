<?php

declare(strict_types=1);

namespace TradingBot\Strategies\NySession;

use DateTimeImmutable;
use DateTimeZone;

/**
 * New York session clock. Candle open times are UTC milliseconds.
 */
final class NySessionClock
{
    public const ZONE = 'America/New_York';

    public const RANGE_START_MINUTE = 4 * 60;
    public const RANGE_END_MINUTE = 8 * 60 + 30;
    public const TRADE_START_MINUTE = 9 * 60 + 30;
    public const TRADE_END_MINUTE = 11 * 60;

    public static function at(int $openTimeMs): DateTimeImmutable
    {
        $seconds = intdiv(max(0, $openTimeMs), 1000);

        return (new DateTimeImmutable('@' . $seconds))->setTimezone(new DateTimeZone(self::ZONE));
    }

    public static function minuteOfDay(DateTimeImmutable $ny): int
    {
        return ((int) $ny->format('G')) * 60 + (int) $ny->format('i');
    }

    public static function isWeekday(DateTimeImmutable $ny): bool
    {
        $day = (int) $ny->format('N');

        return $day >= 1 && $day <= 5;
    }

    public static function inRangeWindow(DateTimeImmutable $ny): bool
    {
        $minute = self::minuteOfDay($ny);

        return $minute >= self::RANGE_START_MINUTE && $minute < self::RANGE_END_MINUTE;
    }

    public static function inTradeWindow(DateTimeImmutable $ny): bool
    {
        $minute = self::minuteOfDay($ny);

        return $minute >= self::TRADE_START_MINUTE && $minute < self::TRADE_END_MINUTE;
    }
}
