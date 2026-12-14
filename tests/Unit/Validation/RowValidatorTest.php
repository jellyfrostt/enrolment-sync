<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Validation;

use DateTimeImmutable;
use EnrolmentSync\Csv\ColumnMap;
use EnrolmentSync\Csv\CsvRecord;
use EnrolmentSync\Domain\Reason;
use EnrolmentSync\Domain\Timestamp;
use EnrolmentSync\Validation\Rejection;
use EnrolmentSync\Validation\RowValidator;
use EnrolmentSync\Validation\ValidRow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RowValidatorTest extends TestCase
{
    private const array HEADER = [
        'email', 'first_name', 'last_name', 'course_code', 'role',
        'starts_at', 'ends_at', 'status', 'source_updated_at', 'notes',
    ];

    /** The import's "now"; source_updated_at may be at most 24 hours later. */
    private const string NOW = '2026-12-14T10:00:00Z';

    private const array GOOD = [
        'email' => ' Jane.Doe@Example.com ',
        'first_name' => 'JANE',
        'last_name' => "o'neil",
        'course_code' => ' cs101 ',
        'role' => 'Student',
        'starts_at' => '2026-03-01T09:00:00',
        'ends_at' => '2026-11-01T17:00:00',
        'status' => 'ACTIVE',
        'source_updated_at' => '2026-02-01T08:00:00',
        'notes' => 'anything',
    ];

    public function testNormalisesAValidRow(): void
    {
        $row = $this->validate(self::GOOD);

        self::assertInstanceOf(ValidRow::class, $row);
        self::assertSame('jane.doe@example.com', $row->email);
        self::assertSame('Jane', $row->firstName);
        self::assertSame("O'Neil", $row->lastName);
        self::assertSame('CS101', $row->courseCode);
        self::assertSame('student', $row->role);
        self::assertSame('active', $row->status);
        self::assertSame('2026-02-28T20:00:00Z', Timestamp::toIso($row->startsAt));
        self::assertSame('2026-11-01T04:00:00Z', Timestamp::toIso($row->endsAt));
        self::assertSame('2026-01-31T19:00:00Z', Timestamp::toIso($row->sourceUpdatedAt));
    }

    public function testEndsAtEqualToStartsAtIsAllowed(): void
    {
        self::assertInstanceOf(ValidRow::class, $this->validate(['ends_at' => '2026-03-01T09:00:00'] + self::GOOD));
    }

    /**
     * @return iterable<string, array{array<string, string>, Reason, string}>
     */
    public static function singleProblems(): iterable
    {
        yield 'empty email' => [['email' => '  '], Reason::MissingField, 'email is empty'];
        yield 'invalid email' => [['email' => 'a@b@c.com'], Reason::InvalidEmail, 'exactly one "@"'];
        yield 'empty last name' => [['last_name' => ''], Reason::MissingField, 'last_name is empty'];
        yield 'punctuation name' => [['first_name' => 'N/A'], Reason::MissingField, 'placeholder'];
        yield 'empty course' => [['course_code' => ''], Reason::MissingField, 'course_code is empty'];
        yield 'unknown role' => [['role' => 'tutor'], Reason::MissingField, 'unknown role "tutor"'];
        yield 'empty role' => [['role' => ''], Reason::MissingField, 'role is empty'];
        yield 'unknown status' => [['status' => 'deleted'], Reason::MissingField, 'unknown status "deleted"'];
        yield 'empty date' => [['starts_at' => ''], Reason::MissingField, 'starts_at is empty'];
        yield 'bad date' => [['starts_at' => '01/03/2026'], Reason::BadDate, 'starts_at "01/03/2026"'];
        yield 'bad source date' => [['source_updated_at' => '2026-02-30'], Reason::BadDate, 'source_updated_at'];
        yield 'DST gap' => [['starts_at' => '2026-09-27T02:30:00'], Reason::BadDate, 'does not exist'];
        yield 'ends before start' => [
            ['ends_at' => '2026-02-28T09:00:00'], Reason::EndsBeforeStart, 'is before starts_at',
        ];
    }

    /**
     * @param array<string, string> $overrides
     */
    #[DataProvider('singleProblems')]
    public function testSingleProblem(array $overrides, Reason $reason, string $messageFragment): void
    {
        $rejection = $this->validate($overrides + self::GOOD);

        self::assertInstanceOf(Rejection::class, $rejection);
        self::assertSame($reason, $rejection->reason);
        self::assertStringContainsString($messageFragment, $rejection->message());
    }

    /**
     * @return iterable<string, array{array<string, string>, Reason, int}>
     */
    public static function severalProblems(): iterable
    {
        yield 'missing field beats invalid email' => [
            ['email' => 'not-an-email', 'last_name' => ''], Reason::MissingField, 2,
        ];
        yield 'invalid email beats bad date' => [
            ['email' => 'x@y', 'starts_at' => 'soon'], Reason::InvalidEmail, 2,
        ];
        yield 'bad date beats ends before start' => [
            ['source_updated_at' => 'yesterday', 'ends_at' => '2026-01-01'], Reason::BadDate, 2,
        ];
        yield 'unknown role beats everything else' => [
            ['role' => 'dean', 'email' => 'x', 'ends_at' => '2025-01-01', 'source_updated_at' => '?'],
            Reason::MissingField,
            4,
        ];
    }

    /**
     * @param array<string, string> $overrides
     */
    #[DataProvider('severalProblems')]
    public function testOneReasonByPrecedenceButEveryMessage(array $overrides, Reason $reason, int $messageCount): void
    {
        $rejection = $this->validate($overrides + self::GOOD);

        self::assertInstanceOf(Rejection::class, $rejection);
        self::assertSame($reason, $rejection->reason);
        self::assertCount($messageCount, $rejection->messages);
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function sourceUpdatedAtAroundNow(): iterable
    {
        yield 'now' => ['2026-12-14T10:00:00Z', null];
        yield 'now + 23 hours' => ['2026-12-15T09:00:00Z', null];
        yield 'now + 24 hours exactly' => ['2026-12-15T10:00:00Z', null];
        yield 'now + 24 hours + 1 microsecond' => ['2026-12-15T10:00:00.000001Z', 'is more than 24 hours in'];
        yield 'now + 25 hours' => [
            '2026-12-15T11:00:00Z',
            'is more than 24 hours in the future (latest accepted: 2026-12-15T10:00:00Z)',
        ];
        yield 'now + 25 hours in local time' => ['2026-12-16T00:00:00', 'is more than 24 hours in the future'];
        yield 'far future' => ['2099-01-01T00:00:00', 'source_updated_at "2099-01-01T00:00:00" is more than'];
    }

    #[DataProvider('sourceUpdatedAtAroundNow')]
    public function testSourceUpdatedAtMayNotBeInTheFuture(string $sourceUpdatedAt, ?string $problem): void
    {
        $result = $this->validate(['source_updated_at' => $sourceUpdatedAt] + self::GOOD);

        if ($problem === null) {
            self::assertInstanceOf(ValidRow::class, $result);
        } else {
            self::assertInstanceOf(Rejection::class, $result);
            self::assertSame(Reason::BadDate, $result->reason);
            self::assertStringContainsString($problem, $result->message());
        }
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function controlCharactersInMessages(): iterable
    {
        yield 'role' => [['role' => "stu\x00dent"], 'unknown role "stu\\u0000dent"'];
        yield 'status' => [['status' => "act\u{0085}ive"], 'unknown status "act\\u0085ive"'];
        yield 'email' => [['email' => "a\x1B@example.com"], 'email "a\\u001B@example.com"'];
        yield 'date' => [['starts_at' => "2026-03-01\x00"], 'starts_at "2026-03-01\\u0000"'];
        yield 'name' => [['first_name' => "\x00-\x00"], 'first_name "\\u0000-\\u0000" has no letters'];
    }

    /**
     * @param array<string, string> $overrides
     */
    #[DataProvider('controlCharactersInMessages')]
    public function testMessagesShowControlCharactersEscaped(array $overrides, string $message): void
    {
        $rejection = $this->validate($overrides + self::GOOD);

        self::assertInstanceOf(Rejection::class, $rejection);
        self::assertStringContainsString($message, $rejection->message());
        self::assertDoesNotMatchRegularExpression('/[\x00-\x1F\x7F]|\xC2[\x80-\x9F]/', $rejection->message());
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function valuesAsWritten(): iterable
    {
        yield 'placeholder name' => [['first_name' => ' N/A '], 'first_name "N/A" is a placeholder'];
        yield 'email' => [['email' => 'Ann <U@Example.com>'], 'email "Ann <U@Example.com>" contains'];
        yield 'role' => [['role' => ' Tutor '], 'unknown role "Tutor"'];
        yield 'status' => [['status' => 'DELETED'], 'unknown status "DELETED"'];
    }

    /**
     * @param array<string, string> $overrides
     */
    #[DataProvider('valuesAsWritten')]
    public function testMessagesQuoteTheValueAsWrittenNotTheNormalisedOne(array $overrides, string $message): void
    {
        $rejection = $this->validate($overrides + self::GOOD);

        self::assertInstanceOf(Rejection::class, $rejection);
        self::assertStringContainsString($message, $rejection->message());
    }

    public function testFutureStartAndEndAreFine(): void
    {
        $row = $this->validate(['starts_at' => '2030-01-01', 'ends_at' => '2099-12-31'] + self::GOOD);

        self::assertInstanceOf(ValidRow::class, $row);
    }

    public function testTheFutureSkewIsConfigurable(): void
    {
        $validator = new RowValidator(new DateTimeImmutable(self::NOW), maxFutureSkewSeconds: 0);

        $result = $this->validate(['source_updated_at' => '2026-12-14T10:00:01Z'] + self::GOOD, $validator);

        self::assertInstanceOf(Rejection::class, $result);
        self::assertSame(Reason::BadDate, $result->reason);
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function skews(): iterable
    {
        yield 'zero' => [0, 'is more than 0 seconds in the future (latest accepted: 2026-12-14T10:00:00Z)'];
        yield 'seconds' => [90, 'is more than 90 seconds in the future'];
        yield 'one minute' => [60, 'is more than 1 minute in the future'];
        yield 'minutes' => [1800, 'is more than 30 minutes in the future'];
        yield 'one hour' => [3600, 'is more than 1 hour in the future (latest accepted: 2026-12-14T11:00:00Z)'];
        yield 'hours' => [172_800, 'is more than 48 hours in the future'];
    }

    #[DataProvider('skews')]
    public function testTheMessageNamesTheConfiguredSkew(int $skewSeconds, string $message): void
    {
        $validator = new RowValidator(new DateTimeImmutable(self::NOW), maxFutureSkewSeconds: $skewSeconds);

        $result = $this->validate(['source_updated_at' => '2099-01-01T00:00:00Z'] + self::GOOD, $validator);

        self::assertInstanceOf(Rejection::class, $result);
        self::assertStringContainsString($message, $result->message());
    }

    public function testMissingFieldStillWinsOverAFutureSourceUpdatedAt(): void
    {
        $rejection = $this->validate(['source_updated_at' => '2099-01-01T00:00:00', 'status' => ''] + self::GOOD);

        self::assertInstanceOf(Rejection::class, $rejection);
        self::assertSame(Reason::MissingField, $rejection->reason);
        self::assertSame([
            'status is empty',
            'source_updated_at "2099-01-01T00:00:00" is more than 24 hours in the future'
                . ' (latest accepted: 2026-12-15T10:00:00Z)',
        ], $rejection->messages);
    }

    public function testImplausibleYearIsBadDate(): void
    {
        $rejection = $this->validate(['starts_at' => '0001-01-01'] + self::GOOD);

        self::assertInstanceOf(Rejection::class, $rejection);
        self::assertSame(Reason::BadDate, $rejection->reason);
        self::assertSame('starts_at "0001-01-01" is outside the plausible range 1970-2100', $rejection->message());
    }

    public function testEndsBeforeStartIsOnlyCheckedWhenBothDatesParse(): void
    {
        $rejection = $this->validate(['starts_at' => 'garbage', 'ends_at' => '1999-01-01'] + self::GOOD);

        self::assertInstanceOf(Rejection::class, $rejection);
        self::assertSame(Reason::BadDate, $rejection->reason);
        self::assertCount(1, $rejection->messages);
    }

    public function testRejectionCarriesNormalisedKeyForDisplay(): void
    {
        $rejection = $this->validate(['starts_at' => 'garbage'] + self::GOOD);

        self::assertInstanceOf(Rejection::class, $rejection);
        self::assertSame('jane.doe@example.com', $rejection->email);
        self::assertSame('CS101', $rejection->courseCode);
        self::assertSame('student', $rejection->role);
    }

    public function testTooFewFieldsIsMissingField(): void
    {
        $rejection = $this->validator()->validate(
            new CsvRecord(1, 2, ['a@example.com', 'Jane', 'Doe', 'CS101']),
            ColumnMap::fromHeader(self::HEADER),
        );

        self::assertInstanceOf(Rejection::class, $rejection);
        self::assertSame(Reason::MissingField, $rejection->reason);
        self::assertSame('row has 4 fields but the header has 10', $rejection->message());
        self::assertSame('a@example.com', $rejection->email);
        self::assertSame('CS101', $rejection->courseCode);
    }

    public function testARowMayLeaveOutTrailingColumnsThatAreNotRequired(): void
    {
        $header = [...self::HEADER, 'comment'];
        $values = array_values(self::GOOD);
        array_pop($values); // no notes, no comment: exporters drop trailing empty fields

        $row = $this->validator()->validate(new CsvRecord(1, 2, $values), ColumnMap::fromHeader($header));

        self::assertInstanceOf(ValidRow::class, $row);
        self::assertSame('jane.doe@example.com', $row->email);
    }

    public function testARowThatLeavesOutARequiredTrailingColumnIsMissingField(): void
    {
        // notes before source_updated_at, so the short row loses a required column
        $header = ['notes', ...array_slice(self::HEADER, 0, 9)];
        $values = ['anything', ...array_slice(array_values(self::GOOD), 0, 8)];

        $rejection = $this->validator()->validate(new CsvRecord(1, 2, $values), ColumnMap::fromHeader($header));

        self::assertInstanceOf(Rejection::class, $rejection);
        self::assertSame(Reason::MissingField, $rejection->reason);
        self::assertSame('row has 9 fields but the header has 10', $rejection->message());
    }

    public function testExtraEmptyFieldsAreIgnored(): void
    {
        $values = array_values(self::GOOD);
        $values[] = '';
        $values[] = ' ';

        self::assertInstanceOf(ValidRow::class, $this->validator()->validate(
            new CsvRecord(1, 2, $values),
            ColumnMap::fromHeader(self::HEADER),
        ));
    }

    public function testExtraNonEmptyFieldsMeanTheColumnsCannotBeTrusted(): void
    {
        $values = array_values(self::GOOD);
        $values[] = 'shifted';

        $rejection = $this->validator()->validate(new CsvRecord(1, 2, $values), ColumnMap::fromHeader(self::HEADER));

        self::assertInstanceOf(Rejection::class, $rejection);
        self::assertSame(Reason::MissingField, $rejection->reason);
        self::assertStringContainsString('cannot be trusted', $rejection->message());
    }

    /**
     * @param array<string, string> $fields
     */
    private function validate(array $fields, ?RowValidator $validator = null): ValidRow|Rejection
    {
        $values = array_map(static fn (string $column): string => $fields[$column], self::HEADER);

        return ($validator ?? $this->validator())->validate(
            new CsvRecord(1, 2, $values),
            ColumnMap::fromHeader(self::HEADER),
        );
    }

    private function validator(): RowValidator
    {
        return new RowValidator(new DateTimeImmutable(self::NOW));
    }
}
