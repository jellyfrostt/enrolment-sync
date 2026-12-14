<?php

declare(strict_types=1);

namespace EnrolmentSync\Domain;

use DateTimeImmutable;

/**
 * Timestamps travel through the import as int microseconds since the Unix epoch (UTC).
 * These helpers convert them for SQL parameters and for display.
 */
final class Timestamp
{
    /** "2026-02-10 19:00:00.000000+00", a literal PostgreSQL parses as timestamptz. */
    public static function toSql(int $micros): string
    {
        return self::toDateTime($micros)->format('Y-m-d H:i:s.u') . '+00';
    }

    /** "2026-02-10T19:00:00Z", with a fraction only when there is one. */
    public static function toIso(int $micros): string
    {
        $dateTime = self::toDateTime($micros);

        return $dateTime->format('u') === '000000'
            ? $dateTime->format('Y-m-d\TH:i:s\Z')
            : $dateTime->format('Y-m-d\TH:i:s.u\Z');
    }

    public static function fromDateTime(DateTimeImmutable $dateTime): int
    {
        return $dateTime->getTimestamp() * 1_000_000 + (int) $dateTime->format('u');
    }

    private static function toDateTime(int $micros): DateTimeImmutable
    {
        $seconds = intdiv($micros, 1_000_000);
        $fraction = $micros % 1_000_000;
        if ($fraction < 0) {
            $seconds--;
            $fraction += 1_000_000;
        }
        $dateTime = DateTimeImmutable::createFromFormat('U u', sprintf('%d %06d', $seconds, $fraction));
        assert($dateTime !== false);

        return $dateTime;
    }
}
