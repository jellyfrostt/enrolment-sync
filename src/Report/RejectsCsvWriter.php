<?php

declare(strict_types=1);

namespace EnrolmentSync\Report;

use EnrolmentSync\Import\PlannedRow;
use EnrolmentSync\Import\RowSink;

/**
 * rejects.csv (ARCHITECTURE §8.1): every skip and conflict row with its original header and
 * values, then line, physical_line, action, reason and message.
 *
 * UTF-8 with BOM so Excel detects the encoding, every field quoted, CRLF line endings, and
 * cells that a spreadsheet would run as a formula are prefixed with an apostrophe.
 */
final class RejectsCsvWriter implements RowSink
{
    private const array EXTRA_COLUMNS = ['line', 'physical_line', 'action', 'reason', 'message'];

    private bool $headerWritten = false;

    /**
     * @param resource $stream
     */
    public function __construct(private $stream)
    {
    }

    public function accept(PlannedRow $row): void
    {
        if (!$this->headerWritten) {
            $this->writeHeader($row->rawHeader);
        }
        if (!$row->action->needsAttention()) {
            return;
        }
        // Keep the original columns aligned with the header, whatever the row's field count was.
        $values = array_slice(array_pad($row->rawValues, count($row->rawHeader), ''), 0, count($row->rawHeader));
        $this->writeRecord([
            ...$values,
            (string) $row->line,
            (string) $row->physicalLine,
            $row->action->value,
            $row->reason->value,
            (string) $row->message,
        ]);
    }

    /** Makes sure the file has a header even when the import had no rows at all. */
    public function finish(): void
    {
        if (!$this->headerWritten) {
            $this->writeHeader([]);
        }
    }

    /**
     * @param list<string> $header
     */
    private function writeHeader(array $header): void
    {
        fwrite($this->stream, "\xEF\xBB\xBF");
        $this->writeRecord([...$header, ...self::EXTRA_COLUMNS]);
        $this->headerWritten = true;
    }

    /**
     * @param list<string> $cells
     */
    private function writeRecord(array $cells): void
    {
        fwrite($this->stream, implode(',', array_map(self::cell(...), $cells)) . "\r\n");
    }

    private static function cell(string $value): string
    {
        if ($value !== '' && str_contains("=+-@\t\r", $value[0])) {
            $value = "'" . $value;
        }

        return '"' . str_replace('"', '""', $value) . '"';
    }
}
