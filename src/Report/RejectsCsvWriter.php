<?php

declare(strict_types=1);

namespace EnrolmentSync\Report;

use EnrolmentSync\Import\PlannedRow;
use EnrolmentSync\Import\RowSink;

/**
 * rejects.csv (ARCHITECTURE §8.1): every skip and conflict row with its original header and
 * values, then _line, _physical_line, _action, _reason, _message and _extra_fields.
 *
 * The added columns start with "_" so they cannot clash with the file's own columns (a file may
 * have a "message" column), and a fixed rejects.csv can be imported again: they are unknown
 * columns there and ignored. _extra_fields keeps, as a JSON array, the values of a row that had
 * more fields than the header, so no raw value is lost.
 *
 * UTF-8 with BOM so Excel detects the encoding, every field quoted, CRLF line endings, and
 * cells that a spreadsheet would run as a formula are prefixed with an apostrophe.
 */
final class RejectsCsvWriter implements RowSink
{
    private const array EXTRA_COLUMNS = ['_line', '_physical_line', '_action', '_reason', '_message', '_extra_fields'];

    private const int JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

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
        $columns = count($row->rawHeader);
        $values = array_slice(array_pad($row->rawValues, $columns, ''), 0, $columns);
        $extra = array_slice($row->rawValues, $columns);
        $this->writeRecord([
            ...$values,
            (string) $row->line,
            (string) $row->physicalLine,
            $row->action->value,
            $row->reason->value,
            (string) $row->message,
            $extra === [] ? '' : json_encode($extra, self::JSON_FLAGS),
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
        Output::write($this->stream, "\xEF\xBB\xBF");
        $this->writeRecord([...$header, ...self::EXTRA_COLUMNS]);
        $this->headerWritten = true;
    }

    /**
     * @param list<string> $cells
     */
    private function writeRecord(array $cells): void
    {
        Output::write($this->stream, implode(',', array_map(self::cell(...), $cells)) . "\r\n");
    }

    private static function cell(string $value): string
    {
        if ($value !== '' && str_contains("=+-@\t\r\n", $value[0])) {
            $value = "'" . $value;
        }

        return '"' . str_replace('"', '""', $value) . '"';
    }
}
