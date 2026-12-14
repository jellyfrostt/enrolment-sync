<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Domain\Action;
use EnrolmentSync\Domain\Reason;
use EnrolmentSync\Domain\Timestamp;
use EnrolmentSync\Validation\ValidRow;

/**
 * Rule 4: compares an in-file winner with what is stored. Pure: no I/O.
 *
 * Two records are compared, each with its own source_updated_at watermark: the enrolment and,
 * for the person's name-source row only, the person's names. Each comparison follows one rule:
 * - nothing stored                                  -> write every field
 * - stored data is different, row at least as new   -> write the changed fields
 * - same data, row newer                            -> write the watermark (it must advance, or an
 *                                                      older file could later overwrite newer data)
 * - same data, row not newer                        -> nothing to write
 * - different data, stored newer                    -> stale: the stored data is kept
 * A written watermark is listed as a change like any other field.
 *
 * The row's action then follows from the two comparisons:
 * - stale enrolment          -> skip / stale_source (its names are not written either)
 * - no enrolment stored      -> create
 * - anything to write        -> update (stale names are kept, and the message says so)
 * - stale names, nothing else -> skip / stale_source
 * - otherwise                -> unchanged
 */
final class RowClassifier
{
    public function classify(
        ValidRow $row,
        bool $isNameSource,
        ?StoredEnrolment $enrolment,
        ?StoredPerson $person,
    ): Decision {
        $enrolmentComparison = self::compare(
            self::enrolmentFields($row, $enrolment),
            'source_updated_at',
            $enrolment?->sourceUpdatedAt,
            $row->sourceUpdatedAt,
        );
        if ($enrolment !== null && $enrolmentComparison->isStale) {
            return self::stale(sprintf(
                'the database has newer data for this enrolment (stored source_updated_at %s, row %s)',
                Timestamp::toIso($enrolment->sourceUpdatedAt),
                Timestamp::toIso($row->sourceUpdatedAt),
            ));
        }

        $namesComparison = $isNameSource
            ? self::compare(
                self::nameFields($row, $person),
                'person_source_updated_at',
                $person?->sourceUpdatedAt,
                $row->sourceUpdatedAt,
            )
            : Comparison::nothingToWrite();
        $namesKept = $person !== null && $namesComparison->isStale ? sprintf(
            'names not changed: the database has newer names (source_updated_at %s)',
            Timestamp::toIso($person->sourceUpdatedAt),
        ) : null;
        $changes = [...$enrolmentComparison->changes, ...$namesComparison->changes];
        $writesEnrolment = $enrolmentComparison->writes();
        $writesPerson = $namesComparison->writes();

        if ($enrolment === null) {
            return new Decision(Action::Create, Reason::Ok, $namesKept, $changes, $writesEnrolment, $writesPerson);
        }
        if ($changes !== []) {
            return new Decision(Action::Update, Reason::Ok, $namesKept, $changes, $writesEnrolment, $writesPerson);
        }
        if ($person !== null && $namesComparison->isStale) {
            return self::stale(sprintf(
                'the database has newer names for this person (stored source_updated_at %s, row %s)',
                Timestamp::toIso($person->sourceUpdatedAt),
                Timestamp::toIso($row->sourceUpdatedAt),
            ));
        }

        return new Decision(Action::Unchanged, Reason::Ok, null, [], false, false);
    }

    /**
     * One record against its stored version (the rule in the class comment).
     *
     * @param array<string, array{?string, string}> $fields field => [stored, row]; stored null when nothing is stored
     */
    private static function compare(array $fields, string $watermarkField, ?int $storedAt, int $rowAt): Comparison
    {
        $changes = [];
        foreach ($fields as $field => [$from, $to]) {
            if ($from !== $to) {
                $changes[] = new Change($field, $from, $to);
            }
        }
        if ($storedAt !== null && $storedAt > $rowAt) {
            return $changes === [] ? Comparison::nothingToWrite() : Comparison::stale();
        }
        if ($storedAt !== $rowAt) {
            $changes[] = new Change($watermarkField, self::iso($storedAt), Timestamp::toIso($rowAt));
        }

        return new Comparison(false, $changes);
    }

    /**
     * @return array<string, array{?string, string}>
     */
    private static function enrolmentFields(ValidRow $row, ?StoredEnrolment $stored): array
    {
        return [
            'role' => [$stored?->role, $row->role],
            'starts_at' => [self::iso($stored?->startsAt), Timestamp::toIso($row->startsAt)],
            'ends_at' => [self::iso($stored?->endsAt), Timestamp::toIso($row->endsAt)],
            'status' => [$stored?->status, $row->status],
        ];
    }

    /**
     * @return array<string, array{?string, string}>
     */
    private static function nameFields(ValidRow $row, ?StoredPerson $stored): array
    {
        return [
            'first_name' => [$stored?->firstName, $row->firstName],
            'last_name' => [$stored?->lastName, $row->lastName],
        ];
    }

    private static function stale(string $message): Decision
    {
        return new Decision(Action::Skip, Reason::StaleSource, $message, [], false, false);
    }

    private static function iso(?int $micros): ?string
    {
        return $micros === null ? null : Timestamp::toIso($micros);
    }
}
