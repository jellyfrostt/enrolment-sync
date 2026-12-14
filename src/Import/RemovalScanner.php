<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * Finds stored enrolments that no row of the file mentions (ARCHITECTURE §4.2) by streaming
 * the stored keys and checking each against the in-file index. On apply each one is also
 * recorded as a deletion.
 */
final class RemovalScanner
{
    /**
     * @return int number of removals
     */
    public function scan(InFileIndex $index, StoredState $state, ?RemovalSink $sink, ?PlannedWrites $writes): int
    {
        $count = 0;
        foreach ($state->allEnrolmentKeys() as $stored) {
            if ($index->mentions($stored->email, $stored->courseCode)) {
                continue;
            }
            $count++;
            $sink?->accept($stored);
            $writes?->remove($stored);
        }

        return $count;
    }
}
