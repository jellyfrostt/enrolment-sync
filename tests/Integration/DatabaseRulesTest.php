<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Domain\Action;
use EnrolmentSync\Tests\Support\CsvBuilder;
use EnrolmentSync\Tests\Support\IntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Rule 4 and names (ARCHITECTURE §4, §4.1) against real stored data.
 */
final class DatabaseRulesTest extends IntegrationTestCase
{
    private const string STORED_TS = '2026-02-10T08:00:00';
    private const string LATE = '2026-02-09T08:00:00';

    /**
     * @return iterable<string, array{array<string, string>, string, string, string}>
     */
    public static function staleness(): iterable
    {
        yield 'newer row updates' => [
            ['source_updated_at' => '2026-02-11T08:00:00', 'status' => 'suspended'],
            '1 update ok', 'suspended', '2026-02-10 19:00:00+00',
        ];
        yield 'older row with other data is stale and keeps stored data' => [
            ['source_updated_at' => '2026-02-09T08:00:00', 'status' => 'suspended'],
            '1 skip stale_source', 'active', '2026-02-09 19:00:00+00',
        ];
        yield 'equal timestamp with other data updates' => [
            ['source_updated_at' => self::STORED_TS, 'status' => 'suspended'],
            '1 update ok', 'suspended', '2026-02-09 19:00:00+00',
        ];
        yield 'older row with identical data is unchanged' => [
            ['source_updated_at' => '2026-02-09T08:00:00'],
            '1 unchanged ok', 'active', '2026-02-09 19:00:00+00',
        ];
        yield 'only a newer timestamp updates and advances the watermark' => [
            ['source_updated_at' => '2026-02-12T08:00:00'],
            '1 update ok', 'active', '2026-02-11 19:00:00+00',
        ];
    }

    /**
     * @param array<string, string> $row
     */
    #[DataProvider('staleness')]
    public function testStalenessAgainstTheDatabase(
        array $row,
        string $expected,
        string $storedStatus,
        string $storedWatermark,
    ): void {
        $this->apply(CsvBuilder::csv([['source_updated_at' => self::STORED_TS]]));

        self::assertSame([$expected], $this->apply(CsvBuilder::csv([$row]))->summary());
        self::assertSame(
            [['status' => $storedStatus, 'source_updated_at' => $storedWatermark]],
            $this->rows('SELECT status, source_updated_at::text AS source_updated_at FROM enrolments'),
        );
    }

    public function testPreviewShowsFieldChangesForUpdates(): void
    {
        $this->apply(CsvBuilder::csv([['source_updated_at' => self::STORED_TS]]));

        $row = $this->preview(CsvBuilder::csv([[
            'source_updated_at' => '2026-02-11T08:00:00',
            'ends_at' => '2026-12-01T17:00:00',
        ]]))->rows[0];

        self::assertSame([
            ['field' => 'ends_at', 'from' => '2026-11-01T04:00:00Z', 'to' => '2026-12-01T04:00:00Z'],
            ['field' => 'source_updated_at', 'from' => '2026-02-09T19:00:00Z', 'to' => '2026-02-10T19:00:00Z'],
            ['field' => 'person_source_updated_at', 'from' => '2026-02-09T19:00:00Z', 'to' => '2026-02-10T19:00:00Z'],
        ], array_map(static fn ($change): array => $change->toArray(), $row->changes));
    }

    public function testNamesComeFromTheNewestValidRowOfThePersonOnly(): void
    {
        $sink = $this->apply(CsvBuilder::csv([
            ['course_code' => 'A', 'first_name' => 'OLD', 'source_updated_at' => '2026-02-01T08:00:00'],
            ['course_code' => 'B', 'first_name' => 'newest', 'source_updated_at' => '2026-02-05T08:00:00'],
            // newer, but a duplicate of line 2: does not count
            ['course_code' => 'B', 'first_name' => 'Duplicate', 'source_updated_at' => '2026-02-09T08:00:00'],
            // newer, but in a role conflict: never sets names
            ['course_code' => 'C', 'first_name' => 'Conflict', 'role' => 'teacher', 'source_updated_at' => self::LATE],
            ['course_code' => 'C', 'first_name' => 'Conflict', 'role' => 'student', 'source_updated_at' => self::LATE],
            // newest of all, but invalid
            ['course_code' => 'D', 'first_name' => 'Invalid', 'source_updated_at' => self::LATE, 'status' => '?'],
        ]));

        self::assertSame(
            ['1 create ok', '2 create ok', '3 skip duplicate_in_file', '4 conflict role_conflict_in_file',
                '5 conflict role_conflict_in_file', '6 skip missing_field'],
            $sink->summary(),
        );
        self::assertSame(
            [['first_name' => 'Newest', 'last_name' => 'Smith', 'source_updated_at' => '2026-02-04 19:00:00+00']],
            $this->rows('SELECT first_name, last_name, source_updated_at::text AS source_updated_at FROM people'),
        );
    }

    public function testNewPersonWhoseNameSourceComesInALaterChunkGetsTheRightNames(): void
    {
        $rows = [['email' => 'late@example.com', 'course_code' => 'FIRST', 'first_name' => 'Early',
            'source_updated_at' => '2026-02-01T08:00:00']];
        for ($i = 0; $i < 600; $i++) {
            $rows[] = ['email' => "filler$i@example.com"];
        }
        $rows[] = ['email' => 'late@example.com', 'course_code' => 'LAST', 'first_name' => 'Later',
            'source_updated_at' => '2026-02-03T08:00:00'];

        $sink = $this->apply(CsvBuilder::csv($rows));

        $created = array_filter($sink->rows, static fn ($row): bool => $row->action === Action::Create);
        self::assertCount(602, $created);
        self::assertSame('Later', $this->scalar("SELECT first_name FROM people WHERE email = 'late@example.com'"));
        self::assertSame(2, $this->intScalar(
            "SELECT count(*) FROM enrolments e JOIN people p ON p.id = e.person_id WHERE p.email = 'late@example.com'",
        ));
        $nameChanges = array_values(array_filter(
            $sink->rows[601]->changes,
            static fn ($change): bool => $change->field === 'first_name',
        ));
        self::assertSame(
            [['field' => 'first_name', 'from' => null, 'to' => 'Later']],
            array_map(static fn ($change): array => $change->toArray(), $nameChanges),
            'the placeholder person from line 1 is reported as new, exactly as in the preview',
        );
    }

    public function testNewPersonWhoseNameSourceIsInTheSameChunkGetsTheRightNames(): void
    {
        $sink = $this->apply(CsvBuilder::csv([
            ['course_code' => 'A', 'first_name' => 'Early', 'source_updated_at' => '2026-02-01T08:00:00'],
            ['course_code' => 'B', 'first_name' => 'Later', 'source_updated_at' => '2026-02-03T08:00:00'],
        ]));

        self::assertSame(['1 create ok', '2 create ok'], $sink->summary());
        self::assertSame('Later', $this->scalar('SELECT first_name FROM people'));
        self::assertSame(2, $this->intScalar('SELECT count(*) FROM enrolments'));
        $nameChanges = array_map(
            static fn ($row): array => array_values(array_filter(
                array_map(static fn ($change): array => $change->toArray(), $row->changes),
                static fn (array $change): bool => $change['field'] === 'first_name',
            )),
            $sink->rows,
        );
        self::assertSame([[], [['field' => 'first_name', 'from' => null, 'to' => 'Later']]], $nameChanges);
    }

    public function testNewerStoredNamesAreKept(): void
    {
        $this->apply(CsvBuilder::csv([
            ['course_code' => 'A', 'first_name' => 'Stored', 'source_updated_at' => self::STORED_TS],
        ]));

        $sink = $this->apply(CsvBuilder::csv([
            ['course_code' => 'A', 'first_name' => 'Stored', 'source_updated_at' => '2026-02-10T08:00:00'],
            ['course_code' => 'B', 'first_name' => 'Older', 'source_updated_at' => '2026-02-01T08:00:00'],
        ]));

        self::assertSame(['1 unchanged ok', '2 create ok'], $sink->summary());
        self::assertSame('Stored', $this->scalar('SELECT first_name FROM people'));
    }

    public function testUpdateThatKeepsNewerStoredNamesShowsTheEnrolmentChange(): void
    {
        $this->apply(CsvBuilder::csv([
            ['course_code' => 'A', 'first_name' => 'Old', 'source_updated_at' => '2026-02-03T08:00:00'],
            ['course_code' => 'B', 'first_name' => 'Old', 'source_updated_at' => '2026-02-05T08:00:00'],
        ]));

        $row = $this->preview(CsvBuilder::csv([
            ['course_code' => 'A', 'first_name' => 'New', 'source_updated_at' => '2026-02-04T08:00:00'],
            ['course_code' => 'B', 'first_name' => 'Old', 'source_updated_at' => '2026-02-02T08:00:00'],
        ]))->rows[0];

        self::assertSame([Action::Update, 'names not changed: the database has newer names'
            . ' (source_updated_at 2026-02-04T19:00:00Z)'], [$row->action, $row->message]);
        self::assertSame(
            [['field' => 'source_updated_at', 'from' => '2026-02-02T19:00:00Z', 'to' => '2026-02-03T19:00:00Z']],
            array_map(static fn ($change): array => $change->toArray(), $row->changes),
        );
    }

    public function testEmailsThatDifferOnlyInCaseAreOnePerson(): void
    {
        $this->apply(CsvBuilder::csv([['email' => 'Ana@Example.COM', 'course_code' => 'A']]));

        self::assertSame(
            ['1 unchanged ok', '2 create ok'],
            $this->apply(CsvBuilder::csv([
                ['email' => 'ana@example.com', 'course_code' => 'a'],
                ['email' => ' ANA@EXAMPLE.COM', 'course_code' => 'B'],
            ]))->summary(),
        );
        self::assertSame(1, $this->intScalar('SELECT count(*) FROM people'));
    }
}
