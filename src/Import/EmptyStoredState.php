<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * Stored state of a database without the schema: nothing is stored. Lets a dry run work
 * against an empty database without creating anything.
 */
final class EmptyStoredState implements StoredState
{
    public function revision(): int
    {
        return 0;
    }

    public function enrolments(array $keys): array
    {
        return [];
    }

    public function people(array $emails): array
    {
        return [];
    }

    public function allEnrolmentKeys(): iterable
    {
        return [];
    }
}
