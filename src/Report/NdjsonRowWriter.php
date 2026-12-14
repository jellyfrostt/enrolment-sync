<?php

declare(strict_types=1);

namespace EnrolmentSync\Report;

use EnrolmentSync\Import\PlannedRow;
use EnrolmentSync\Import\Removal;
use EnrolmentSync\Import\RemovalSink;
use EnrolmentSync\Import\RowSink;

/**
 * One JSON object per line: PlannedRow::toArray() (the API's PreviewRow) or Removal::toArray().
 * Lets the HTTP API filter and page a preview by streaming a file instead of holding it.
 */
final class NdjsonRowWriter implements RowSink, RemovalSink
{
    /**
     * @param resource $stream
     */
    public function __construct(private $stream)
    {
    }

    public function accept(PlannedRow|Removal $item): void
    {
        Output::write($this->stream, json_encode(
            $item->toArray(),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        ) . "\n");
    }
}
