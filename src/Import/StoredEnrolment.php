<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * An enrolment as stored in the database. Timestamps are UTC microseconds.
 */
final readonly class StoredEnrolment
{
    public function __construct(
        public string $role,
        public int $startsAt,
        public int $endsAt,
        public string $status,
        public int $sourceUpdatedAt,
    ) {
    }
}
