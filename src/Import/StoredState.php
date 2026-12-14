<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * Read access to what is stored, in bounded batches (PDO pgsql buffers whole results).
 */
interface StoredState
{
    /** sync_state.revision; 0 when there is no schema. */
    public function revision(): int;

    /**
     * @param list<array{string, string}> $keys (email, course_code) pairs, at most a few hundred
     * @return array<string, StoredEnrolment> keyed by InFileIndex::key()
     */
    public function enrolments(array $keys): array;

    /**
     * People with real names; placeholders created earlier in the same apply are left out.
     *
     * @param list<string> $emails at most a few hundred
     * @return array<string, StoredPerson> keyed by email
     */
    public function people(array $emails): array;

    /**
     * Every stored enrolment key, streamed through a server-side cursor, ordered by email and course.
     *
     * @return iterable<Removal>
     */
    public function allEnrolmentKeys(): iterable;
}
