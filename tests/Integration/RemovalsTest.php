<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Exception\NoValidRowsException;
use EnrolmentSync\Tests\Support\CsvBuilder;
use EnrolmentSync\Tests\Support\IntegrationTestCase;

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

    public function testHeaderOnlyFileIsRefusedToo(): void
    {
        $this->expectException(NoValidRowsException::class);

        $this->apply(CsvBuilder::HEADER . "\n");
    }
}
