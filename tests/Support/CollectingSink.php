<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

use EnrolmentSync\Import\PlannedRow;
use EnrolmentSync\Import\Removal;
use EnrolmentSync\Import\RemovalSink;
use EnrolmentSync\Import\RowSink;

/**
 * Keeps everything it receives. Only for tests with small files.
 */
final class CollectingSink implements RowSink, RemovalSink
{
    /** @var list<PlannedRow> */
    public array $rows = [];

    /** @var list<Removal> */
    public array $removals = [];

    public function accept(PlannedRow|Removal $item): void
    {
        if ($item instanceof PlannedRow) {
            $this->rows[] = $item;
        } else {
            $this->removals[] = $item;
        }
    }

    /**
     * @return list<string> "line action reason" per row, easy to compare in assertions
     */
    public function summary(): array
    {
        return array_map(
            static fn (PlannedRow $row): string
                => sprintf('%d %s %s', $row->line, $row->action->value, $row->reason->value),
            $this->rows,
        );
    }
}
