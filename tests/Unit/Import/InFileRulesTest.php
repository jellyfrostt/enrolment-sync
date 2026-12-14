<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Import;

use DateTimeImmutable;
use EnrolmentSync\Csv\CsvFile;
use EnrolmentSync\Import\EmptyStoredState;
use EnrolmentSync\Import\InFileIndex;
use EnrolmentSync\Import\Planner;
use EnrolmentSync\Tests\Support\CollectingSink;
use EnrolmentSync\Tests\Support\CsvBuilder;
use EnrolmentSync\Tests\Support\TemporaryFiles;
use EnrolmentSync\Validation\RowValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Rules 1-3 (validation, role conflicts, in-file duplicates) against an empty database.
 */
final class InFileRulesTest extends TestCase
{
    use TemporaryFiles;

    /**
     * @return iterable<string, array{list<array<string, string>>, list<string>}>
     */
    public static function cases(): iterable
    {
        yield 'distinct enrolments are all created' => [
            [['course_code' => 'CS101'], ['course_code' => 'BIO150'], ['email' => 'b@example.com']],
            ['1 create ok', '2 create ok', '3 create ok'],
        ];
        yield 'exact duplicate' => [
            [[], []],
            ['1 create ok', '2 skip duplicate_in_file'],
        ];
        yield 'later row with newer source_updated_at is still a duplicate' => [
            [[], ['source_updated_at' => '2026-02-05T08:00:00', 'status' => 'suspended']],
            ['1 create ok', '2 skip duplicate_in_file'],
        ];
        yield 'later row with older source_updated_at is stale' => [
            [[], ['source_updated_at' => '2026-01-05T08:00:00']],
            ['1 create ok', '2 skip stale_source'],
        ];
        yield 'later rows are compared with the first occurrence, not the previous one' => [
            [
                ['source_updated_at' => '2026-02-10T00:00:00'],
                ['source_updated_at' => '2026-02-20T00:00:00'],
                ['source_updated_at' => '2026-02-01T00:00:00'],
                ['source_updated_at' => '2026-02-15T00:00:00'],
            ],
            ['1 create ok', '2 skip duplicate_in_file', '3 skip stale_source', '4 skip duplicate_in_file'],
        ];
        yield 'role conflict marks every row, duplicates included' => [
            [['role' => 'student'], ['role' => 'student'], ['role' => 'teacher'], ['course_code' => 'BIO150']],
            ['1 conflict role_conflict_in_file', '2 conflict role_conflict_in_file',
                '3 conflict role_conflict_in_file', '4 create ok'],
        ];
        yield 'invalid rows take no part: an invalid first row lets the later valid row win' => [
            [['starts_at' => 'soon'], [], []],
            ['1 skip bad_date', '2 create ok', '3 skip duplicate_in_file'],
        ];
        yield 'an invalid row with another role causes no conflict' => [
            [['role' => 'teacher', 'email' => 'a@example'], ['role' => 'student']],
            ['1 skip invalid_email', '2 create ok'],
        ];
        yield 'email and course case and spacing differences are the same key' => [
            [
                ['email' => 'Ana@Example.com', 'course_code' => 'cs101'],
                ['email' => ' ana@example.COM', 'course_code' => ' CS101 '],
            ],
            ['1 create ok', '2 skip duplicate_in_file'],
        ];
        yield 'same email and role in another course is not a duplicate' => [
            [['course_code' => 'CS101'], ['course_code' => 'CS102']],
            ['1 create ok', '2 create ok'],
        ];
    }

    /**
     * @param list<array<string, string>> $rows
     * @param list<string> $expected
     */
    #[DataProvider('cases')]
    public function testInFileRules(array $rows, array $expected): void
    {
        self::assertSame($expected, $this->plan(CsvBuilder::csv($rows))->summary());
    }

    public function testSampleFileAgainstAnEmptyDatabase(): void
    {
        $sink = $this->plan((string) file_get_contents(__DIR__ . '/../../../sample/enrolments_sample.csv'));

        $expected = [];
        foreach (range(1, 36) as $line) {
            $expected[] = match ($line) {
                5 => '5 skip invalid_email',
                10 => '10 skip missing_field',
                15, 16 => $line . ' conflict role_conflict_in_file',
                default => $line . ' create ok',
            };
        }
        self::assertSame($expected, $sink->summary());
    }

    public function testRowsCarryMessagesAndKeys(): void
    {
        $rows = $this->plan(CsvBuilder::csv([
            ['role' => 'student'],
            ['role' => 'Teacher', 'email' => 'A@EXAMPLE.COM'],
            ['email' => 'b@example.com', 'source_updated_at' => '2026-02-01T08:00:00'],
            ['email' => 'b@example.com', 'source_updated_at' => '2026-01-01T08:00:00'],
        ]))->rows;

        self::assertSame('a@example.com', $rows[1]->email);
        self::assertSame('teacher', $rows[1]->role);
        self::assertSame(
            'same email and course appear with different roles in this file: student (line 1), teacher (line 2)',
            $rows[1]->message,
        );
        self::assertSame(
            'older than line 3 with the same email, course and role '
            . '(source_updated_at 2025-12-31T19:00:00Z < 2026-01-31T19:00:00Z)',
            $rows[3]->message,
        );
        self::assertNull($rows[2]->message);
        self::assertSame(['field' => 'role', 'from' => null, 'to' => 'student'], $rows[2]->changes[0]->toArray());
        self::assertSame(['first_name', 'last_name', 'person_source_updated_at'], array_map(
            static fn ($change): string => $change->field,
            array_slice($rows[2]->changes, -3),
        ));
    }

    public function testEveryRowOfARoleConflictNamesEachRoleWithItsFirstLine(): void
    {
        $rows = $this->plan(CsvBuilder::csv([
            ['role' => 'student'],
            ['role' => 'student'],
            ['course_code' => 'OTHER'],
            ['role' => 'teacher'],
            ['role' => 'assistant'],
            ['role' => 'teacher'],
        ]))->rows;

        $expected = 'same email and course appear with different roles in this file: '
            . 'student (line 1), teacher (line 4), assistant (line 5)';
        foreach ([0, 1, 3, 4, 5] as $position) {
            self::assertSame($expected, $rows[$position]->message, 'line ' . ($position + 1));
        }
        self::assertNull($rows[2]->message);
    }

    public function testNameSourceIsTheNewestNonConflictingWinnerWithTiesToTheEarliestLine(): void
    {
        $file = CsvFile::open($this->temporaryFile(CsvBuilder::csv([
            ['course_code' => 'A', 'source_updated_at' => '2026-02-01T00:00:00'],
            ['course_code' => 'B', 'source_updated_at' => '2026-02-03T00:00:00'],
            ['course_code' => 'C', 'source_updated_at' => '2026-02-03T00:00:00'],
            ['course_code' => 'D', 'source_updated_at' => '2026-02-09T00:00:00', 'role' => 'teacher'],
            ['course_code' => 'D', 'source_updated_at' => '2026-02-09T00:00:00', 'role' => 'student'],
            ['course_code' => 'B', 'source_updated_at' => '2026-02-08T00:00:00'],
            ['course_code' => 'E', 'source_updated_at' => '2026-02-20T00:00:00', 'ends_at' => 'never'],
        ])));

        $index = InFileIndex::build($file, self::validator());

        self::assertSame([false, true, false, false, false, false, false], array_map(
            static fn (int $line): bool => $index->isNameSource('a@example.com', $line),
            range(1, 7),
        ));
        self::assertSame(7, $index->totalRows());
        self::assertSame(3, $index->winners(), 'lines 1, 2 and 3; line 6 duplicates line 2');
    }

    public function testInvalidRowsStillProtectTheirKeyFromRemoval(): void
    {
        $file = CsvFile::open($this->temporaryFile(CsvBuilder::csv([
            ['email' => 'Typo@Example.com', 'course_code' => 'bio150', 'starts_at' => '31/02/2026'],
            ['email' => 'valid@example.com', 'course_code' => 'CS101'],
            ['email' => '', 'course_code' => 'MATH1'],
        ])));

        $index = InFileIndex::build($file, self::validator());

        self::assertTrue($index->mentions('typo@example.com', 'BIO150'));
        self::assertTrue($index->mentions('valid@example.com', 'CS101'));
        self::assertFalse($index->mentions('valid@example.com', 'BIO150'));
    }

    private static function validator(): RowValidator
    {
        return new RowValidator(new DateTimeImmutable('2026-12-14T00:00:00Z'));
    }

    private function plan(string $csv): CollectingSink
    {
        $file = CsvFile::open($this->temporaryFile($csv));
        $sink = new CollectingSink();
        $index = InFileIndex::build($file, self::validator());
        (new Planner(self::validator()))->plan($file, $index, new EmptyStoredState(), null, $sink);

        return $sink;
    }
}
