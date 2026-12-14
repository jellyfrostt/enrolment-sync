<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Import;

use EnrolmentSync\Domain\Action;
use EnrolmentSync\Domain\Reason;
use EnrolmentSync\Import\Change;
use EnrolmentSync\Import\RowClassifier;
use EnrolmentSync\Import\StoredEnrolment;
use EnrolmentSync\Import\StoredPerson;
use EnrolmentSync\Validation\ValidRow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Rule 4: an in-file winner against the stored enrolment and person.
 */
final class RowClassifierTest extends TestCase
{
    /** 2026-01-01, 2026-01-02 and 2026-01-03 at 00:00 UTC, in microseconds. */
    private const int T1 = 1_767_225_600_000_000;
    private const int T2 = 1_767_312_000_000_000;
    private const int T3 = 1_767_398_400_000_000;

    /**
     * @return iterable<string, array{array<string, mixed>, ?array<string, mixed>, Action, Reason, bool, list<string>}>
     */
    public static function enrolmentCases(): iterable
    {
        yield 'nothing stored' => [[], null, Action::Create, Reason::Ok, true,
            ['role', 'starts_at', 'ends_at', 'status', 'source_updated_at']];
        yield 'identical' => [[], [], Action::Unchanged, Reason::Ok, false, []];
        yield 'newer row with other data' => [['ts' => self::T3, 'status' => 'suspended'], [], Action::Update,
            Reason::Ok, true, ['status', 'source_updated_at']];
        yield 'older row with other data is stale' => [['ts' => self::T1, 'status' => 'suspended'], [], Action::Skip,
            Reason::StaleSource, false, []];
        yield 'equal timestamp with other data updates' => [['role' => 'teacher'], [], Action::Update, Reason::Ok, true,
            ['role']];
        yield 'older row with identical data is unchanged' => [['ts' => self::T1], [], Action::Unchanged, Reason::Ok,
            false, []];
        yield 'only a newer timestamp still updates (the watermark advances)' => [['ts' => self::T3], [],
            Action::Update, Reason::Ok, true, ['source_updated_at']];
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed>|null $stored
     * @param list<string> $changedFields
     */
    #[DataProvider('enrolmentCases')]
    public function testEnrolmentAgainstTheDatabase(
        array $row,
        ?array $stored,
        Action $action,
        Reason $reason,
        bool $writes,
        array $changedFields,
    ): void {
        $decision = (new RowClassifier())->classify(
            self::row($row),
            false,
            $stored === null ? null : self::enrolment($stored),
            null,
        );

        self::assertSame([$action, $reason, $writes, false], [
            $decision->action,
            $decision->reason,
            $decision->writesEnrolment,
            $decision->writesPerson,
        ]);
        self::assertSame($changedFields, self::fields($decision->changes));
    }

    public function testStaleMessageNamesBothTimestamps(): void
    {
        $decision = (new RowClassifier())->classify(
            self::row(['ts' => self::T1, 'status' => 'suspended']),
            false,
            self::enrolment([]),
            null,
        );

        self::assertSame(
            'the database has newer data for this enrolment (stored source_updated_at 2026-01-02T00:00:00Z, '
            . 'row 2026-01-01T00:00:00Z)',
            $decision->message,
        );
    }

    public function testUpdateChangesShowStoredAndNewValues(): void
    {
        $decision = (new RowClassifier())->classify(
            self::row(['ts' => self::T3, 'role' => 'teacher']),
            false,
            self::enrolment([]),
            null,
        );

        self::assertEquals([
            new Change('role', 'student', 'teacher'),
            new Change('source_updated_at', '2026-01-02T00:00:00Z', '2026-01-03T00:00:00Z'),
        ], $decision->changes);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, bool, ?StoredPerson, Action, Reason, bool, list<string>}>
     */
    public static function personCases(): iterable
    {
        $same = new StoredPerson('Ana', 'Smith', self::T2);
        yield 'not the name source: names are not compared' => [['first' => 'Zed'], false, $same, Action::Unchanged,
            Reason::Ok, false, []];
        yield 'name source, same names' => [[], true, $same, Action::Unchanged, Reason::Ok, false, []];
        yield 'name source, new names, same timestamp' => [['first' => 'Anna'], true, $same, Action::Update, Reason::Ok,
            true, ['first_name']];
        yield 'name source, stored names newer' => [['first' => 'Anna', 'ts' => self::T1], true,
            new StoredPerson('Ana', 'Smith', self::T2), Action::Skip, Reason::StaleSource, false, []];
        yield 'name source, same names, newer row advances the person watermark' => [[], true,
            new StoredPerson('Ana', 'Smith', self::T1), Action::Update, Reason::Ok, true, ['person_source_updated_at']];
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string> $changedFields
     */
    #[DataProvider('personCases')]
    public function testNamesOfTheNameSourceRow(
        array $row,
        bool $isNameSource,
        ?StoredPerson $person,
        Action $action,
        Reason $reason,
        bool $writesPerson,
        array $changedFields,
    ): void {
        $decision = (new RowClassifier())->classify(self::row($row), $isNameSource, self::enrolment([]), $person);

        self::assertSame(
            [$action, $reason, $writesPerson],
            [$decision->action, $decision->reason, $decision->writesPerson],
        );
        self::assertSame($changedFields, self::fields($decision->changes));
    }

    public function testPersonWatermarkMovingWithTheEnrolmentIsListedToo(): void
    {
        $decision = (new RowClassifier())->classify(
            self::row(['ts' => self::T3]),
            true,
            self::enrolment([]),
            new StoredPerson('Ana', 'Smith', self::T2),
        );

        self::assertSame(Action::Update, $decision->action);
        self::assertTrue($decision->writesPerson);
        self::assertSame(['source_updated_at', 'person_source_updated_at'], self::fields($decision->changes));
    }

    public function testNewNamesWithANewerRowListTheMovingPersonWatermark(): void
    {
        $decision = (new RowClassifier())->classify(
            self::row(['first' => 'Anna']),
            true,
            self::enrolment([]),
            new StoredPerson('Ana', 'Smith', self::T1),
        );

        self::assertSame(Action::Update, $decision->action);
        self::assertFalse($decision->writesEnrolment);
        self::assertEquals([
            new Change('first_name', 'Ana', 'Anna'),
            new Change('person_source_updated_at', '2026-01-01T00:00:00Z', '2026-01-02T00:00:00Z'),
        ], $decision->changes);
    }

    public function testUpdateThatKeepsNewerNamesStillListsTheEnrolmentWatermark(): void
    {
        $decision = (new RowClassifier())->classify(
            self::row(['ts' => self::T2, 'first' => 'Anna']),
            true,
            self::enrolment(['ts' => self::T1]),
            new StoredPerson('Ana', 'Smith', self::T3),
        );

        self::assertSame(Action::Update, $decision->action);
        self::assertFalse($decision->writesPerson);
        self::assertEquals(
            [new Change('source_updated_at', '2026-01-01T00:00:00Z', '2026-01-02T00:00:00Z')],
            $decision->changes,
        );
        self::assertSame(
            'names not changed: the database has newer names (source_updated_at 2026-01-03T00:00:00Z)',
            $decision->message,
        );
    }

    public function testNewPersonGetsNamesOnCreate(): void
    {
        $decision = (new RowClassifier())->classify(self::row([]), true, null, null);

        self::assertSame(Action::Create, $decision->action);
        self::assertTrue($decision->writesPerson);
        self::assertSame(
            ['role', 'starts_at', 'ends_at', 'status', 'source_updated_at', 'first_name', 'last_name',
                'person_source_updated_at'],
            self::fields($decision->changes),
        );
    }

    public function testEnrolmentUpdateKeepsNewerStoredNames(): void
    {
        $decision = (new RowClassifier())->classify(
            self::row(['ts' => self::T2, 'status' => 'suspended', 'first' => 'Anna']),
            true,
            self::enrolment(['ts' => self::T1]),
            new StoredPerson('Ana', 'Smith', self::T3),
        );

        self::assertSame(Action::Update, $decision->action);
        self::assertTrue($decision->writesEnrolment);
        self::assertFalse($decision->writesPerson);
        self::assertSame(['status', 'source_updated_at'], self::fields($decision->changes));
        self::assertStringContainsString('names not changed', (string) $decision->message);
    }

    public function testStaleEnrolmentNeverWritesNames(): void
    {
        $decision = (new RowClassifier())->classify(
            self::row(['ts' => self::T1, 'status' => 'suspended', 'first' => 'Anna']),
            true,
            self::enrolment(['ts' => self::T2]),
            new StoredPerson('Ana', 'Smith', self::T1),
        );

        self::assertSame(Action::Skip, $decision->action);
        self::assertFalse($decision->writesPerson);
    }

    /**
     * @param array<string, mixed> $values
     */
    private static function row(array $values): ValidRow
    {
        return new ValidRow(
            'ana@example.com',
            self::string($values, 'first', 'Ana'),
            'Smith',
            'CS101',
            self::string($values, 'role', 'student'),
            self::T1,
            self::T3,
            self::string($values, 'status', 'active'),
            self::int($values, 'ts', self::T2),
        );
    }

    /**
     * @param array<string, mixed> $values
     */
    private static function enrolment(array $values): StoredEnrolment
    {
        return new StoredEnrolment(
            self::string($values, 'role', 'student'),
            self::T1,
            self::T3,
            self::string($values, 'status', 'active'),
            self::int($values, 'ts', self::T2),
        );
    }

    /**
     * @param array<string, mixed> $values
     */
    private static function string(array $values, string $key, string $default): string
    {
        $value = $values[$key] ?? $default;

        return is_string($value) ? $value : $default;
    }

    /**
     * @param array<string, mixed> $values
     */
    private static function int(array $values, string $key, int $default): int
    {
        $value = $values[$key] ?? $default;

        return is_int($value) ? $value : $default;
    }

    /**
     * @param list<Change> $changes
     * @return list<string>
     */
    private static function fields(array $changes): array
    {
        return array_map(static fn (Change $change): string => $change->field, $changes);
    }
}
