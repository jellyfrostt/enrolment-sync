<?php

declare(strict_types=1);

namespace EnrolmentSync\Csv;

/**
 * One data record exactly as it was in the file (values are not trimmed).
 */
final readonly class CsvRecord
{
    /**
     * @param int $line 1-based data row number (header and blank records not counted)
     * @param int $physicalLine 1-based line in the file where the record starts
     * @param list<string> $values
     * @param bool $decodedAsWindows1252 the record was not valid UTF-8 and was read as Windows-1252
     */
    public function __construct(
        public int $line,
        public int $physicalLine,
        public array $values,
        public bool $decodedAsWindows1252 = false,
    ) {
    }
}
