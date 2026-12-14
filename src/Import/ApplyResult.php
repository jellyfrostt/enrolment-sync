<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use DateTimeImmutable;

/**
 * Result of ImportService::apply() (the API's ApplyResult, ARCHITECTURE §9).
 */
final readonly class ApplyResult
{
    public function __construct(
        public int $runId,
        public DateTimeImmutable $appliedAt,
        public int $totalRows,
        public Counts $counts,
        public int $removed,
        /** sync_state.revision after the apply */
        public int $revision,
    ) {
    }

    /**
     * @return array{
     *     run_id: int, applied_at: string, total_rows: int,
     *     counts: array{actions: array<string, int>, reasons: array<string, int>}, removed: int
     * }
     */
    public function toArray(): array
    {
        return [
            'run_id' => $this->runId,
            'applied_at' => $this->appliedAt->format(DATE_ATOM),
            'total_rows' => $this->totalRows,
            'counts' => $this->counts->toArray(),
            'removed' => $this->removed,
        ];
    }
}
