<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use DateTimeImmutable;
use EnrolmentSync\Domain\Action;
use EnrolmentSync\Domain\Reason;
use EnrolmentSync\Domain\Timestamp;
use EnrolmentSync\Import\ChangeWriter;
use EnrolmentSync\Import\Decision;
use EnrolmentSync\Import\PlannedWrites;
use EnrolmentSync\Tests\Support\CsvBuilder;
use EnrolmentSync\Tests\Support\IntegrationTestCase;
use EnrolmentSync\Validation\ValidRow;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Defence in depth (ARCHITECTURE §6): even when told to write, the SQL itself refuses to
 * overwrite newer stored data and does not rewrite identical rows.
 */
final class ChangeWriterTest extends IntegrationTestCase
{
    private const string STORED_AT = '2026-02-10T08:00:00Z';

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function writesTheSqlRefuses(): iterable
    {
        yield 'older row with other data' => ['2026-02-09T08:00:00Z', 'Other', 'suspended'];
        yield 'identical row' => [self::STORED_AT, 'Ana', 'active'];
    }

    #[DataProvider('writesTheSqlRefuses')]
    public function testUpsertsLeaveNewerOrIdenticalRowsUntouched(string $at, string $firstName, string $status): void
    {
        $this->apply(CsvBuilder::csv([['source_updated_at' => self::STORED_AT]]));
        $versions = $this->rowVersions();
        $stored = $this->storedData();
        $writes = new PlannedWrites();
        $writes->add(
            new ValidRow(
                'a@example.com',
                $firstName,
                'Smith',
                'CS101',
                'student',
                self::micros('2026-02-28T20:00:00Z'),
                self::micros('2026-11-01T04:00:00Z'),
                $status,
                self::micros($at),
            ),
            new Decision(Action::Update, Reason::Ok, null, [], writesEnrolment: true, writesPerson: true),
        );

        $this->pdo()->exec('BEGIN');
        $changed = (new ChangeWriter($this->pdo()))->write($writes);
        $this->pdo()->exec('COMMIT');

        self::assertSame(0, $changed);
        self::assertSame($stored, $this->storedData());
        self::assertSame($versions, $this->rowVersions(), 'no row was rewritten (xmin and updated_at kept)');
    }

    private static function micros(string $iso): int
    {
        return Timestamp::fromDateTime(new DateTimeImmutable($iso));
    }
}
