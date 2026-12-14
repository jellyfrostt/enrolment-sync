<?php

declare(strict_types=1);

namespace EnrolmentSync\Validation;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Parses the ISO-8601 subset the exports use into UTC microseconds since the epoch.
 *
 * Without an offset a value is wall-clock time in the institution's zone (Pacific/Auckland):
 * - a time inside the spring-forward gap does not exist and is rejected;
 * - a time inside the autumn fall-back hour exists twice and resolves to the earlier
 *   instant (daylight time, +13:00).
 * An explicit "Z" or "+HH:MM" / "+HHMM" offset is unambiguous and honoured as given.
 *
 * Instants outside [1970-01-01T00:00:00Z, 2100-01-01T00:00:00Z) are rejected as implausible:
 * exports write 0001-01-01 or 9999-12-31 for "unknown", and two-digit years become year 0026.
 */
final class DateTimeParser
{
    private const string PATTERN = '/^(\d{4})-(\d{2})-(\d{2})'
        . '(?:[Tt ](\d{2}):(\d{2})(?::(\d{2})(?:\.(\d{1,6}))?)?([Zz]|[+-]\d{2}:?\d{2})?)?$/';

    private const string WALL_CLOCK = 'Y-m-d H:i:s';

    /** 2100-01-01T00:00:00Z in microseconds; the plausible range ends just before it. */
    private const int PLAUSIBLE_END = 4_102_444_800_000_000;

    private readonly DateTimeZone $localZone;

    public function __construct(string $localZone = 'Pacific/Auckland')
    {
        $this->localZone = new DateTimeZone($localZone);
    }

    /**
     * @throws InvalidDateTime
     */
    public function parse(string $value): int
    {
        if (preg_match(self::PATTERN, $value, $m, PREG_UNMATCHED_AS_NULL) !== 1) {
            throw new InvalidDateTime('is not an ISO-8601 date-time (expected YYYY-MM-DDTHH:MM:SS)');
        }
        [$year, $month, $day] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        [$hour, $minute, $second] = [(int) ($m[4] ?? 0), (int) ($m[5] ?? 0), (int) ($m[6] ?? 0)];
        $micros = (int) str_pad($m[7] ?? '', 6, '0');

        if (!checkdate($month, $day, $year)) {
            throw new InvalidDateTime('is not a real calendar date');
        }
        if ($hour > 23 || $minute > 59 || $second > 59) {
            throw new InvalidDateTime('is not a valid time of day');
        }

        $wallClock = sprintf('%04d-%02d-%02d %02d:%02d:%02d', $year, $month, $day, $hour, $minute, $second);
        $seconds = $m[8] === null
            ? $this->localSeconds($wallClock)
            : $this->offsetSeconds($wallClock, $m[8]);

        $instant = $seconds * 1_000_000 + $micros;
        if ($instant < 0 || $instant >= self::PLAUSIBLE_END) {
            throw new InvalidDateTime('is outside the plausible range 1970-2100');
        }

        return $instant;
    }

    private function offsetSeconds(string $wallClock, string $offset): int
    {
        if (strtoupper($offset) === 'Z') {
            $offset = '+00:00';
        }
        $hours = (int) substr($offset, 1, 2);
        $minutes = (int) substr($offset, -2);
        if ($hours > 14 || $minutes > 59) {
            throw new InvalidDateTime('has an impossible UTC offset');
        }
        $zone = new DateTimeZone(sprintf('%s%02d:%02d', $offset[0], $hours, $minutes));

        return $this->createAt($wallClock, $zone)->getTimestamp();
    }

    private function localSeconds(string $wallClock): int
    {
        $parsed = $this->createAt($wallClock, $this->localZone);
        // PHP silently moves a non-existent time forward; round-tripping detects that.
        if ($parsed->format(self::WALL_CLOCK) !== $wallClock) {
            throw new InvalidDateTime(sprintf(
                'does not exist in %s (clocks go forward for daylight saving)',
                $this->localZone->getName(),
            ));
        }

        // PHP picks the later of two identical wall-clock times; prefer the earlier one if it exists.
        $seconds = $parsed->getTimestamp();
        $hourEarlier = (new DateTimeImmutable('@' . ($seconds - 3600)))->setTimezone($this->localZone);

        return $hourEarlier->format(self::WALL_CLOCK) === $wallClock ? $seconds - 3600 : $seconds;
    }

    private function createAt(string $wallClock, DateTimeZone $zone): DateTimeImmutable
    {
        $parsed = DateTimeImmutable::createFromFormat('!' . self::WALL_CLOCK, $wallClock, $zone);
        if ($parsed === false) {
            throw new InvalidDateTime('is not a valid date-time');
        }

        return $parsed;
    }
}
