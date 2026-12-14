<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * Finds stored enrolments that no row of the file mentions (ARCHITECTURE §4.2) by streaming
 * the stored keys and checking each against the in-file index. On apply it also deletes them,
 * in batches, while the cursor is still open.
 */
final class RemovalScanner
{
    private const int DELETE_BATCH = 500;

    /**
     * @return int number of removals
     */
    public function scan(InFileIndex $index, StoredState $state, ?RemovalSink $sink, ?ChangeWriter $writer): int
    {
        $count = 0;
        $batch = [];
        foreach ($state->allEnrolmentKeys() as $stored) {
            if ($index->mentions($stored->email, $stored->courseCode)) {
                continue;
            }
            $count++;
            $sink?->accept($stored);
            $batch[] = [$stored->email, $stored->courseCode];
            if (count($batch) >= self::DELETE_BATCH) {
                $writer?->deleteEnrolments($batch);
                $batch = [];
            }
        }
        $writer?->deleteEnrolments($batch);

        return $count;
    }
}
