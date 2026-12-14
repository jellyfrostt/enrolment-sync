<?php

declare(strict_types=1);

namespace EnrolmentSync\Exception;

/**
 * The input file is missing, unreadable, a directory or empty (CLI exit 3).
 */
final class FileException extends SyncException
{
    public function errorCode(): string
    {
        return 'invalid_file';
    }
}
