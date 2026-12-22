<?php

declare(strict_types=1);

namespace TradingBot\Support;

use DateTimeImmutable;
use DateTimeZone;

final class AppTime
{
    public const OFFSET = '+03:30';

    private static int $resetHour = 0;

    private static int $resetMinute = 0;

    public static function configureFromString(string $value): void
    {
        $value = trim($value);

        if (!preg_match('/^(\d{1,2}):(\d{2})$/', $value, $matches)) {
            self::$resetHour = 0;
            self::$resetMinute = 0;

            return;
        }

        self::$resetHour = max(0, min(23, (int) $matches[1]));
        self::$resetMinute = max(0, min(59, (int) $matches[2]));
    }

    public static function resetTimeLabel(): string
    {
        return sprintf('%02d:%02d', self::$resetHour, self::$resetMinute);
    }

    public static function zone(): DateTimeZone
    {
        return new DateTimeZone(self::OFFSET);
    }

    public static function now(): string
    {
        return (new DateTimeImmutable('now', self::zone()))->format('Y-m-d H:i:s');
    }

    public static function hoursAgo(int $hours): string
    {
        return (new DateTimeImmutable('now', self::zone()))
            ->modify('-' . max(0, $hours) . ' hours')
            ->format('Y-m-d H:i:s');
    }

    /** Start of the current trading day in app timezone (respects day reset time). */
    public static function startOfDay(?DateTimeImmutable $reference = null): string
    {
        return self::tradingDayStart($reference)->format('Y-m-d H:i:s');
    }

    /** Last second before the current trading day starts. */
    public static function endOfPreviousDay(?DateTimeImmutable $reference = null): string
    {
        return self::tradingDayStart($reference)
            ->modify('-1 second')
            ->format('Y-m-d H:i:s');
    }

    /** Start of the trading day that ended at the latest reset. */
    public static function startOfPreviousDay(?DateTimeImmutable $reference = null): string
    {
        return self::tradingDayStart($reference)
            ->modify('-1 day')
            ->format('Y-m-d H:i:s');
    }

    /** Calendar date (Y-m-d) of the trading day that ended at the latest reset. */
    public static function previousTradingDay(?DateTimeImmutable $reference = null): string
    {
        return self::tradingDayStart($reference)
            ->modify('-1 day')
            ->format('Y-m-d');
    }

    /** Y-m-d for a unix timestamp (seconds or ms) in the current trading day window. */
    public static function calendarDay(int $unixOrMs): string
    {
        $seconds = $unixOrMs > 1_000_000_000_000 ? intdiv($unixOrMs, 1000) : $unixOrMs;

        return self::tradingDayStart(
            (new DateTimeImmutable('@' . $seconds))->setTimezone(self::zone())
        )->format('Y-m-d');
    }

    private static function tradingDayStart(?DateTimeImmutable $reference = null): DateTimeImmutable
    {
        $now = $reference ?? new DateTimeImmutable('now', self::zone());
        $resetToday = $now->setTime(self::$resetHour, self::$resetMinute, 0);

        if ($now < $resetToday) {
            $resetToday = $resetToday->modify('-1 day');
        }

        return $resetToday;
    }

    public static function fromUnix(int $unix): string
    {
        return (new DateTimeImmutable('@' . $unix))->setTimezone(self::zone())->format('Y-m-d H:i:s');
    }

    public static function toUnix(string $value): int
    {
        $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $value, self::zone());
        if ($dt instanceof DateTimeImmutable) {
            return $dt->getTimestamp();
        }

        $ts = strtotime($value);

        return $ts !== false ? $ts : time();
    }
}
