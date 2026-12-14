<?php

declare(strict_types=1);

namespace EnrolmentSync\Exception;

/**
 * The file is not a usable CSV: missing or duplicate columns, unterminated quote, oversized record (CLI exit 3).
 */
final class CsvFormatException extends SyncException
{
    public function errorCode(): string
    {
        return 'csv_format_error';
    }
}
