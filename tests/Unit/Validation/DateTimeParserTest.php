<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Validation;

use EnrolmentSync\Domain\Timestamp;
use EnrolmentSync\Validation\DateTimeParser;
use EnrolmentSync\Validation\InvalidDateTime;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DateTimeParserTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function validValues(): iterable
    {
        yield 'NZDT (summer, +13)' => ['2026-02-11T08:00:00', '2026-02-10T19:00:00Z'];
        yield 'NZST (winter, +12)' => ['2026-07-01T09:00:00', '2026-06-30T21:00:00Z'];
        yield 'space separator' => ['2026-07-01 09:00:00', '2026-06-30T21:00:00Z'];
        yield 'lower-case t' => ['2026-07-01t09:00:00', '2026-06-30T21:00:00Z'];
        yield 'minutes only' => ['2026-07-01T09:30', '2026-06-30T21:30:00Z'];
        yield 'date only is local midnight' => ['2026-07-01', '2026-06-30T12:00:00Z'];
        yield 'fractional seconds' => ['2026-07-01T09:00:00.5', '2026-06-30T21:00:00.500000Z'];
        yield 'microseconds' => ['2026-07-01T09:00:00.123456', '2026-06-30T21:00:00.123456Z'];
        yield 'Z is UTC' => ['2026-07-01T09:00:00Z', '2026-07-01T09:00:00Z'];
        yield 'lower-case z' => ['2026-07-01T09:00:00z', '2026-07-01T09:00:00Z'];
        yield 'offset with colon' => ['2026-07-01T09:00:00+05:30', '2026-07-01T03:30:00Z'];
        yield 'offset without colon' => ['2026-07-01T09:00:00-0400', '2026-07-01T13:00:00Z'];
        yield 'explicit offset is honoured inside the DST gap' => ['2026-09-27T02:30:00+12:00', '2026-09-26T14:30:00Z'];
        yield 'last second before the gap' => ['2026-09-27T01:59:59', '2026-09-26T13:59:59Z'];
        yield 'first second after the gap' => ['2026-09-27T03:00:00', '2026-09-26T14:00:00Z'];
        yield 'overlap resolves to the earlier NZDT instant' => ['2026-04-05T02:30:00', '2026-04-04T13:30:00Z'];
        yield 'start of the repeated hour is NZDT' => ['2026-04-05T02:00:00', '2026-04-04T13:00:00Z'];
        yield 'after the repeated hour is NZST' => ['2026-04-05T03:00:00', '2026-04-04T15:00:00Z'];
        yield 'leap day' => ['2028-02-29T00:00:00', '2028-02-28T11:00:00Z'];
        yield 'first plausible instant' => ['1970-01-01T00:00:00Z', '1970-01-01T00:00:00Z'];
        yield 'last plausible instant' => ['2099-12-31T23:59:59.999999Z', '2099-12-31T23:59:59.999999Z'];
    }

    #[DataProvider('validValues')]
    public function testParsesToUtc(string $value, string $expectedUtc): void
    {
        self::assertSame($expectedUtc, Timestamp::toIso((new DateTimeParser())->parse($value)));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidValues(): iterable
    {
        yield 'DST gap does not exist' => ['2026-09-27T02:30:00', 'does not exist in Pacific/Auckland'];
        yield 'DST gap start' => ['2026-09-27T02:00:00', 'does not exist'];
        yield 'February 30' => ['2026-02-30T09:00:00', 'calendar date'];
        yield 'February 29 in a common year' => ['2027-02-29', 'calendar date'];
        yield 'month 13' => ['2026-13-01', 'calendar date'];
        yield 'hour 25' => ['2026-03-01T25:00:00', 'time of day'];
        yield 'hour 24' => ['2026-03-01T24:00:00', 'time of day'];
        yield 'second 60' => ['2026-03-01T09:00:60', 'time of day'];
        yield 'day first' => ['11/03/2026', 'ISO-8601'];
        yield 'month first' => ['03/11/2026 09:00', 'ISO-8601'];
        yield 'month name' => ['11 March 2026', 'ISO-8601'];
        yield 'epoch seconds' => ['1773187200', 'ISO-8601'];
        yield 'seven fraction digits' => ['2026-03-01T09:00:00.1234567', 'ISO-8601'];
        yield 'single-digit month' => ['2026-3-01T09:00:00', 'ISO-8601'];
        yield 'offset on a date only' => ['2026-03-01Z', 'ISO-8601'];
        yield 'impossible offset' => ['2026-03-01T09:00:00+15:00', 'offset'];
        yield 'trailing text' => ['2026-03-01T09:00:00 NZDT', 'ISO-8601'];
        yield 'year zero' => ['0000-01-01', 'calendar date'];
        yield 'year 0001 placeholder' => ['0001-01-01', 'outside the plausible range 1970-2100'];
        yield 'year 9999 placeholder' => ['9999-12-31', 'outside the plausible range'];
        yield 'two-digit year' => ['0026-03-01T09:00:00', 'outside the plausible range'];
        yield 'just before 1970' => ['1969-12-31T23:59:59Z', 'outside the plausible range'];
        yield 'local midnight 1970 is still 1969 in UTC' => ['1970-01-01T00:00:00', 'outside the plausible range'];
        yield 'year 2100' => ['2100-01-01T00:00:00Z', 'outside the plausible range'];
    }

    #[DataProvider('invalidValues')]
    public function testRejects(string $value, string $expectedFragment): void
    {
        $this->expectException(InvalidDateTime::class);
        $this->expectExceptionMessage($expectedFragment);

        (new DateTimeParser())->parse($value);
    }

    public function testTimestampSqlFormatKeepsMicroseconds(): void
    {
        $micros = (new DateTimeParser())->parse('2026-06-30T21:00:00.000123Z');

        self::assertSame('2026-06-30 21:00:00.000123+00', Timestamp::toSql($micros));
        self::assertSame('1969-12-31 23:59:59.500000+00', Timestamp::toSql(-500_000));
    }
}
