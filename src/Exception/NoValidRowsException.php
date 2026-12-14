<?php

declare(strict_types=1);

namespace EnrolmentSync\Exception;

/**
 * Apply refused because the file has no valid rows (CLI exit 3, HTTP 422).
 */
final class NoValidRowsException extends SyncException
{
    public function errorCode(): string
    {
        return 'no_valid_rows';
    }
}
