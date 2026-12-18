<?php

declare(strict_types=1);

namespace DoseNest\Support;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Time utilities enforcing UTC storage (YYYY-MM-DDTHH:MM:SSZ) and
 * Africa/Cairo scheduling evaluation.
 */
final class Time
{
    public const STORAGE_FORMAT = 'Y-m-d\TH:i:s\Z';

    private static ?DateTimeImmutable $frozenNowUtc = null;

    /**
     * Freeze current UTC time (used by automated tests for deterministic scheduling).
     */
    public static function setTestNow(?DateTimeImmutable $utcNow): void
    {
        self::$frozenNowUtc = $utcNow?->setTimezone(new DateTimeZone('UTC'));
    }

    /**
     * Current UTC DateTimeImmutable.
     */
    public static function nowUtc(): DateTimeImmutable
    {
        if (self::$frozenNowUtc !== null) {
            return self::$frozenNowUtc;
        }

        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    /**
     * Current DateTimeImmutable in the configured application timezone (default Africa/Cairo).
     */
    public static function nowLocal(string $timezone = 'Africa/Cairo'): DateTimeImmutable
    {
        return self::nowUtc()->setTimezone(new DateTimeZone($timezone));
    }

    /**
     * Format a DateTimeImmutable as canonical UTC ISO-8601 string.
     */
    public static function formatUtc(DateTimeImmutable $dt): string
    {
        return $dt->setTimezone(new DateTimeZone('UTC'))->format(self::STORAGE_FORMAT);
    }

    /**
     * Current UTC timestamp formatted for database storage.
     */
    public static function nowUtcString(): string
    {
        return self::formatUtc(self::nowUtc());
    }

    /**
     * Parse an ISO-8601 datetime string (with or without offset) into UTC.
     */
    public static function parseToUtc(string $value, string $defaultTimezone = 'Africa/Cairo'): DateTimeImmutable
    {
        try {
            $dt = new DateTimeImmutable($value, new DateTimeZone($defaultTimezone));
        } catch (\Throwable $e) {
            throw new InvalidArgumentException('Invalid ISO-8601 datetime format.', 0, $e);
        }

        return $dt->setTimezone(new DateTimeZone('UTC'));
    }

    /**
     * Convert a local date (YYYY-MM-DD) and time (HH:MM) in application timezone to UTC DateTimeImmutable.
     */
    public static function localDateTimeToUtc(
        string $dateYmd,
        string $timeHm,
        string $timezone = 'Africa/Cairo'
    ): DateTimeImmutable {
        $tz = new DateTimeZone($timezone);
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d H:i', "{$dateYmd} {$timeHm}", $tz);
        if ($dt === false) {
            throw new InvalidArgumentException("Invalid local date/time: {$dateYmd} {$timeHm}");
        }

        return $dt->setTimezone(new DateTimeZone('UTC'));
    }

    /**
     * Get the UTC start and end bounds for a local YYYY-MM-DD calendar date.
     *
     * @return array{0: string, 1: string} [startUtcInclusive, endUtcExclusive]
     */
    public static function localDateBoundsUtc(string $dateYmd, string $timezone = 'Africa/Cairo'): array
    {
        $tz = new DateTimeZone($timezone);
        $startLocal = DateTimeImmutable::createFromFormat('!Y-m-d', $dateYmd, $tz);
        if ($startLocal === false) {
            throw new InvalidArgumentException("Invalid date: {$dateYmd}");
        }
        $endLocal = $startLocal->modify('+1 day');

        return [self::formatUtc($startLocal), self::formatUtc($endLocal)];
    }
}
