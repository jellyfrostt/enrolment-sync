<?php

declare(strict_types=1);

namespace EnrolmentSync\Report;

use EnrolmentSync\Import\PlannedRow;
use EnrolmentSync\Import\RowSink;

/**
 * The CLI's JSON report, written row by row (ARCHITECTURE §8):
 *
 *     {"rows":[{"line":1,"action":"create","reason":"ok"},...]}
 *
 * Compact, keys in this order, rows in file order, one trailing newline.
 */
final class JsonRowsWriter implements RowSink
{
    private bool $started = false;

    /**
     * @param resource $stream
     */
    public function __construct(private $stream)
    {
    }

    public function accept(PlannedRow $row): void
    {
        Output::write($this->stream, ($this->started ? ',' : '{"rows":[') . json_encode([
            'line' => $row->line,
            'action' => $row->action->value,
            'reason' => $row->reason->value,
        ], JSON_THROW_ON_ERROR));
        $this->started = true;
    }

    public function finish(): void
    {
        Output::write($this->stream, ($this->started ? '' : '{"rows":[') . "]}\n");
    }
}
