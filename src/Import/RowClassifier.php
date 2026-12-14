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
 * The enrolment and, for the person's name-source row, the person's names are each a record
 * with its own source_updated_at watermark. For each record:
 * - nothing stored                                 -> create
 * - same data, row not newer                       -> unchanged (an older but identical row needs no fixing)
 * - same data, row newer                           -> update (the watermark must advance, or an
 *                                                     older file could later overwrite newer data)
 * - different data, row at least as new as stored -> update
 * - different data, stored newer                   -> stale: stored data is kept
 *
 * A stale enrolment skips the whole row (and its names). Stale names alone only skip the row
 * when nothing else would change; otherwise the row is an update that leaves the names alone.
 */
final class RowClassifier
{
    public function classify(
        ValidRow $row,
        bool $isNameSource,
        ?StoredEnrolment $enrolment,
        ?StoredPerson $person,
    ): Decision {
        $enrolmentChanges = $this->enrolmentChanges($row, $enrolment);
        $personChanges = $isNameSource ? $this->personChanges($row, $person) : [];
        $namesStale = $isNameSource && $person !== null && $personChanges !== []
            && $person->sourceUpdatedAt > $row->sourceUpdatedAt;
        $writesPerson = $isNameSource && !$namesStale
            && ($person === null || $personChanges !== [] || $row->sourceUpdatedAt > $person->sourceUpdatedAt);
        $namesKept = $namesStale ? sprintf(
            'names not changed: the database has newer names (source_updated_at %s)',
            Timestamp::toIso($person->sourceUpdatedAt),
        ) : null;

        if ($enrolment === null) {
            return new Decision(
                Action::Create,
                Reason::Ok,
                $namesKept,
                [...$enrolmentChanges, ...($writesPerson ? $personChanges : [])],
                writesEnrolment: true,
                writesPerson: $writesPerson,
            );
        }

        if ($enrolmentChanges !== [] && $enrolment->sourceUpdatedAt > $row->sourceUpdatedAt) {
            return $this->stale(sprintf(
                'the database has newer data for this enrolment (stored source_updated_at %s, row %s)',
                Timestamp::toIso($enrolment->sourceUpdatedAt),
                Timestamp::toIso($row->sourceUpdatedAt),
            ));
        }
        $writesEnrolment = $enrolmentChanges !== [] || $row->sourceUpdatedAt > $enrolment->sourceUpdatedAt;
        if ($writesEnrolment && $row->sourceUpdatedAt !== $enrolment->sourceUpdatedAt) {
            $enrolmentChanges[] = new Change(
                'source_updated_at',
                Timestamp::toIso($enrolment->sourceUpdatedAt),
                Timestamp::toIso($row->sourceUpdatedAt),
            );
        }

        if ($writesEnrolment || $writesPerson) {
            $changes = [...$enrolmentChanges, ...($writesPerson ? $personChanges : [])];
            // The person's watermark moving along with the enrolment's is bookkeeping, not news.
            // Only list it when it is the sole reason for the update.
            if ($writesPerson && !$writesEnrolment && $personChanges === [] && $person !== null) {
                $changes[] = new Change(
                    'person_source_updated_at',
                    Timestamp::toIso($person->sourceUpdatedAt),
                    Timestamp::toIso($row->sourceUpdatedAt),
                );
            }

            return new Decision(Action::Update, Reason::Ok, $namesKept, $changes, $writesEnrolment, $writesPerson);
        }

        if ($namesStale) {
            return $this->stale(sprintf(
                'the database has newer names for this person (stored source_updated_at %s, row %s)',
                Timestamp::toIso($person->sourceUpdatedAt),
                Timestamp::toIso($row->sourceUpdatedAt),
            ));
        }

        return new Decision(Action::Unchanged, Reason::Ok, null, [], false, false);
    }

    /**
     * Changed enrolment fields. For a new enrolment every field, from null, including
     * source_updated_at; for a stored one only data fields (the watermark is added by the caller).
     *
     * @return list<Change>
     */
    private function enrolmentChanges(ValidRow $row, ?StoredEnrolment $stored): array
    {
        $fields = [
            'role' => [$stored?->role, $row->role],
            'starts_at' => [self::iso($stored?->startsAt), Timestamp::toIso($row->startsAt)],
            'ends_at' => [self::iso($stored?->endsAt), Timestamp::toIso($row->endsAt)],
            'status' => [$stored?->status, $row->status],
        ];
        if ($stored === null) {
            $fields['source_updated_at'] = [null, Timestamp::toIso($row->sourceUpdatedAt)];
        }

        return self::differences($fields);
    }

    /**
     * @return list<Change>
     */
    private function personChanges(ValidRow $row, ?StoredPerson $stored): array
    {
        return self::differences([
            'first_name' => [$stored?->firstName, $row->firstName],
            'last_name' => [$stored?->lastName, $row->lastName],
        ]);
    }

    /**
     * @param array<string, array{?string, string}> $fields field => [stored, row]
     * @return list<Change>
     */
    private static function differences(array $fields): array
    {
        $changes = [];
        foreach ($fields as $field => [$from, $to]) {
            if ($from !== $to) {
                $changes[] = new Change($field, $from, $to);
            }
        }

        return $changes;
    }

    private function stale(string $message): Decision
    {
        return new Decision(Action::Skip, Reason::StaleSource, $message, [], false, false);
    }

    private static function iso(?int $micros): ?string
    {
        return $micros === null ? null : Timestamp::toIso($micros);
    }
}
