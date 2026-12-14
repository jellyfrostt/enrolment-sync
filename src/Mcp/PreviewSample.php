<?php

declare(strict_types=1);

namespace EnrolmentSync\Mcp;

use EnrolmentSync\Domain\Action;
use EnrolmentSync\Import\Counts;
use EnrolmentSync\Import\PlannedRow;
use EnrolmentSync\Import\Removal;
use EnrolmentSync\Import\RemovalSink;
use EnrolmentSync\Import\RowSink;

/**
 * Keeps the first rows a reviewer should look at (updates, skips, conflicts), the first
 * removals and the line numbers of the first rows with a future source_updated_at, and drops
 * the rest, so a preview of any size fits in a tool result.
 */
final class PreviewSample implements RowSink, RemovalSink
{
    /** @var list<PlannedRow> */
    public array $rows = [];

    /** @var list<Removal> */
    public array $removals = [];

    /** @var list<int> lines of the first rows whose source_updated_at is beyond MAX_FUTURE_SKEW */
    public array $futureTimestampLines = [];

    public function __construct(
        private readonly int $maxRows,
        private readonly int $maxRemovals,
        private readonly int $maxFutureTimestampLines = 10,
    ) {
    }

    public function accept(PlannedRow|Removal $item): void
    {
        if ($item instanceof Removal) {
            if (count($this->removals) < $this->maxRemovals) {
                $this->removals[] = $item;
            }

            return;
        }
        if ($item->futureSourceUpdatedAt && count($this->futureTimestampLines) < $this->maxFutureTimestampLines) {
            $this->futureTimestampLines[] = $item->line;
        }
        if (self::needsReview($item->action) && count($this->rows) < $this->maxRows) {
            $this->rows[] = $item;
        }
    }

    /** How many rows of the whole file need review (the sample may hold fewer). */
    public static function rowsNeedingReview(Counts $counts): int
    {
        $total = 0;
        foreach (Action::cases() as $action) {
            $total += self::needsReview($action) ? $counts->action($action) : 0;
        }

        return $total;
    }

    /** Creates and unchanged rows are the expected case; these change existing data or reject rows. */
    private static function needsReview(Action $action): bool
    {
        return $action === Action::Update || $action->needsAttention();
    }
}
