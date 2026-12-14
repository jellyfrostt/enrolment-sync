<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Exception\NoValidRowsException;
use EnrolmentSync\Import\Origin;
use EnrolmentSync\Tests\Support\CollectingSink;
use EnrolmentSync\Tests\Support\CsvBuilder;
use EnrolmentSync\Tests\Support\IntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * "The file is the source of truth" (ARCHITECTURE §4.2).
 */
final class RemovalsTest extends IntegrationTestCase
{
    private const array STORED = [
        ['email' => 'a@example.com', 'course_code' => 'CS101'],
        ['email' => 'a@example.com', 'course_code' => 'BIO150', 'role' => 'teacher'],
        ['email' => 'b@example.com', 'course_code' => 'CS101'],
        ['email' => 'c@example.com', 'course_code' => 'MATH200'],
    ];

    private const string REFUSAL = 'Cannot apply "test.csv": it has no valid rows that can be applied (invalid rows'
        . ' and rows in a role conflict do not count). Applying it would delete every stored enrolment that the'
        . ' file does not mention.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->apply(CsvBuilder::csv(self::STORED));
    }

    public function testEnrolmentsAbsentFromTheFileAreRemovedButPeopleStay(): void
    {
        $sink = $this->apply(CsvBuilder::csv([self::STORED[0]]));

        self::assertSame(
            [
                ['a@example.com', 'BIO150', 'teacher'],
                ['b@example.com', 'CS101', 'student'],
                ['c@example.com', 'MATH200', 'student'],
            ],
            array_map(static fn ($r): array => [$r->email, $r->courseCode, $r->role], $sink->removals),
        );
        self::assertSame(
            [['email' => 'a@example.com', 'course_code' => 'CS101']],
            $this->rows('SELECT p.email, e.course_code FROM enrolments e JOIN people p ON p.id = e.person_id'),
        );
        self::assertSame(3, $this->intScalar('SELECT count(*) FROM people'));
        self::assertSame(3, $this->intScalar('SELECT removed FROM import_runs ORDER BY id DESC LIMIT 1'));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function removalCounts(): iterable
    {
        // Deletions go out in batches of 500; stored keys are read 1000 at a time.
        yield 'one batch' => [500];
        yield 'one batch and one row' => [501];
        yield 'one full fetch' => [1000];
        yield 'one full fetch and one row' => [1001];
    }

    #[DataProvider('removalCounts')]
    public function testEveryRemovalIsDeletedAcrossBatchAndFetchBoundaries(int $count): void
    {
        $this->dropTables();
        $stored = [];
        for ($i = 0; $i < $count; $i++) {
            $stored[] = ['email' => sprintf('p%04d@example.com', $i)];
        }
        $this->apply(CsvBuilder::csv($stored));

        $sink = $this->apply(CsvBuilder::csv([['email' => 'new@example.com']]));

        self::assertCount($count, $sink->removals);
        self::assertSame('p0000@example.com', $sink->removals[0]->email);
        self::assertSame(sprintf('p%04d@example.com', $count - 1), $sink->removals[$count - 1]->email);
        self::assertSame(
            [['email' => 'new@example.com']],
            $this->rows('SELECT p.email FROM enrolments e JOIN people p ON p.id = e.person_id'),
        );
    }

    public function testPreviewReportsRemovalsWithoutDeleting(): void
    {
        $sink = $this->preview(CsvBuilder::csv([self::STORED[0]]));

        self::assertCount(3, $sink->removals);
        self::assertSame(4, $this->intScalar('SELECT count(*) FROM enrolments'));
    }

    public function testAnInvalidRowStillProtectsItsEnrolment(): void
    {
        $sink = $this->apply(CsvBuilder::csv([
            self::STORED[0],
            ['email' => 'A@example.com', 'course_code' => 'bio150', 'starts_at' => 'tomorrow'],
            ['email' => 'B@EXAMPLE.COM', 'course_code' => 'cs101', 'role' => 'dean'],
            ['email' => 'c@example.com', 'course_code' => 'MATH200', 'role' => 'teacher'],
            ['email' => 'c@example.com', 'course_code' => 'MATH200', 'role' => 'student'],
        ]));

        self::assertSame([], $sink->removals);
        self::assertSame(4, $this->intScalar('SELECT count(*) FROM enrolments'));
    }

    public function testFileWithoutValidRowsIsRefusedAndDeletesNothing(): void
    {
        try {
            $this->apply(CsvBuilder::csv([['email' => 'broken'], ['starts_at' => 'never']]));
            self::fail('Apply should have been refused.');
        } catch (NoValidRowsException $e) {
            self::assertStringContainsString('no valid rows', $e->getMessage());
        }

        self::assertSame(4, $this->intScalar('SELECT count(*) FROM enrolments'));
        self::assertSame(1, $this->intScalar('SELECT count(*) FROM import_runs'));
    }

    public function testFileWhoseOnlyValidRowsAreRoleConflictsIsRefused(): void
    {
        try {
            $this->apply(CsvBuilder::csv([
                ['email' => 'c@example.com', 'course_code' => 'MATH200', 'role' => 'teacher'],
                ['email' => 'c@example.com', 'course_code' => 'MATH200', 'role' => 'student'],
                ['email' => 'broken'],
            ]));
            self::fail('Apply should have been refused.');
        } catch (NoValidRowsException $e) {
            self::assertSame(self::REFUSAL, $e->getMessage());
        }

        self::assertSame(4, $this->intScalar('SELECT count(*) FROM enrolments'));
    }

    public function testHeaderOnlyFileIsRefusedToo(): void
    {
        $this->expectException(NoValidRowsException::class);

        $this->apply(CsvBuilder::HEADER . "\n");
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function filesApplyRefuses(): iterable
    {
        yield 'header only' => [CsvBuilder::HEADER . "\n"];
        yield 'only role conflicts and invalid rows' => [CsvBuilder::csv([
            ['email' => 'c@example.com', 'course_code' => 'MATH200', 'role' => 'teacher'],
            ['email' => 'c@example.com', 'course_code' => 'MATH200', 'role' => 'student'],
            ['email' => 'broken'],
        ])];
    }

    #[DataProvider('filesApplyRefuses')]
    public function testThePreviewSaysApplyWillBeRefusedWithTheSameError(string $csv): void
    {
        $file = $this->temporaryFile($csv);

        $summary = $this->service()->preview($file, 'test.csv', Origin::Cli, new CollectingSink());

        self::assertNotNull($summary->applyRefusal);
        self::assertSame('no_valid_rows', $summary->applyRefusal->errorCode());
        self::assertSame(self::REFUSAL, $summary->applyRefusal->getMessage());
        self::assertSame(
            ['code' => 'no_valid_rows', 'message' => self::REFUSAL],
            $summary->toArray()['apply_refusal'],
        );
        try {
            $this->service()->apply($file, 'test.csv', Origin::Cli, null, new CollectingSink());
            self::fail('Apply should have been refused.');
        } catch (NoValidRowsException $e) {
            self::assertSame($summary->applyRefusal->getMessage(), $e->getMessage());
        }
    }

    public function testTheCliDryRunSaysApplyWouldBeRefusedButKeepsTheJsonShape(): void
    {
        $file = $this->temporaryFile(CsvBuilder::HEADER . "\n");

        $text = self::runCli(['import', '--file', $file, '--dry-run']);
        $json = self::runCli(['import', '--file', $file, '--dry-run', '--format=json']);

        self::assertSame(0, $text->exitCode, $text->stderr);
        self::assertStringContainsString(
            "\nApply would be refused (no_valid_rows): Cannot apply \"$file\": it has no valid rows",
            $text->stdout,
        );
        self::assertStringContainsString(
            "\nRemovals: 4 (none would happen, because apply would be refused)\n",
            $text->stdout,
        );
        self::assertSame(0, $json->exitCode, $json->stderr);
        self::assertSame("{\"rows\":[]}\n", $json->stdout);
    }

    public function testThePreviewOfAnApplicableFileHasNoRefusal(): void
    {
        $file = $this->temporaryFile(CsvBuilder::csv([self::STORED[0]]));

        $summary = $this->service()->preview($file, 'test.csv', Origin::Cli, new CollectingSink());

        self::assertNull($summary->applyRefusal);
        self::assertNull($summary->toArray()['apply_refusal']);
    }
}
