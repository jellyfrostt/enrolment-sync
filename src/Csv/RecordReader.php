<?php

declare(strict_types=1);

namespace EnrolmentSync\Csv;

use EnrolmentSync\Exception\CsvFormatException;

/**
 * Splits a decoded stream into RFC 4180 records and remembers on which physical line each
 * record starts.
 *
 * Lines are read with fgets and joined while a quoted field is still open; the joined record
 * is then parsed by str_getcsv (no backslash escape). Tracking the quote state ourselves is
 * what lets us report unterminated quotes and oversized records instead of silently reading
 * the rest of the file into one field.
 */
final class RecordReader
{
    public const int MAX_RECORD_BYTES = 1_048_576;

    private int $physicalLine = 0;

    /** Characters str_getcsv skips before an opening quote (never the delimiter itself). */
    private readonly string $leadingSpace;

    /**
     * @param resource $stream
     */
    public function __construct(private $stream, private readonly string $delimiter)
    {
        $this->leadingSpace = str_replace($delimiter, '', " \t\v\f");
    }

    public function close(): void
    {
        fclose($this->stream);
    }

    /** Skips one physical line (the Excel "sep=" line). */
    public function skipLine(): void
    {
        if (fgets($this->stream, self::MAX_RECORD_BYTES + 2) !== false) {
            $this->physicalLine++;
        }
    }

    /**
     * @return array{list<string>, int}|null the field values and the physical start line, or null at the end
     */
    public function next(): ?array
    {
        $startLine = $this->physicalLine + 1;
        $record = '';
        $inQuotes = false;

        while (true) {
            $line = fgets($this->stream, self::MAX_RECORD_BYTES + 2);
            if ($line === false) {
                // A record only continues onto a next line while a quoted field is open.
                if ($inQuotes) {
                    throw new CsvFormatException(sprintf(
                        'Unterminated quoted field in the record starting on line %d.',
                        $startLine,
                    ));
                }

                return null;
            }
            $this->physicalLine++;
            $record .= $line;
            if (strlen($record) > self::MAX_RECORD_BYTES) {
                throw new CsvFormatException(sprintf(
                    'The record starting on line %d is larger than 1 MiB.',
                    $startLine,
                ));
            }
            $inQuotes = $this->endsInsideQuotes($line, $inQuotes);
            if (!$inQuotes) {
                break;
            }
        }

        // Drop the record's own line ending; line breaks inside quoted fields stay.
        if (str_ends_with($record, "\n")) {
            $record = substr($record, 0, str_ends_with($record, "\r\n") ? -2 : -1);
        }
        $values = array_map(
            static fn (?string $value): string => $value ?? '',
            str_getcsv($record, $this->delimiter, '"', ''),
        );

        return [$values, $startLine];
    }

    /**
     * Follows the quoting rules of str_getcsv across one physical line: a quote opens a quoted
     * field only at the start of a field (after optional spaces), "" inside a quoted field is
     * an escaped quote, and a quote anywhere else is a literal character.
     */
    private function endsInsideQuotes(string $line, bool $inQuotes): bool
    {
        $length = strlen($line);
        $position = 0;
        $atFieldStart = !$inQuotes;

        while ($position < $length) {
            if ($inQuotes) {
                $quote = strpos($line, '"', $position);
                if ($quote === false) {
                    return true;
                }
                if (($line[$quote + 1] ?? '') === '"') {
                    $position = $quote + 2;
                    continue;
                }
                $inQuotes = false;
                $atFieldStart = false;
                $position = $quote + 1;
                continue;
            }
            if ($atFieldStart) {
                $start = $position + strspn($line, $this->leadingSpace, $position);
                if (($line[$start] ?? '') === '"') {
                    $inQuotes = true;
                    $position = $start + 1;
                    continue;
                }
            }
            $delimiter = strpos($line, $this->delimiter, $position);
            if ($delimiter === false) {
                return false;
            }
            $position = $delimiter + 1;
            $atFieldStart = true;
        }

        return $inQuotes;
    }
}
