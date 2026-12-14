<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * One stored record (an enrolment, or a person's names) compared with an in-file row; see RowClassifier.
 */
final readonly class Comparison
{
    /**
     * @param list<Change> $changes what writing the row would change; empty when nothing would be written
     */
    public function __construct(
        public bool $isStale,
        public array $changes,
    ) {
    }

    public static function nothingToWrite(): self
    {
        return new self(false, []);
    }

    public static function stale(): self
    {
        return new self(true, []);
    }

    public function writes(): bool
    {
        return $this->changes !== [];
    }
}
