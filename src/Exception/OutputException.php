<?php

declare(strict_types=1);

namespace EnrolmentSync\Exception;

/**
 * A report, spool or temporary copy could not be written completely, for example because
 * the disk is full (CLI exit 1, HTTP 500).
 */
final class OutputException extends SyncException
{
    public function errorCode(): string
    {
        return 'internal_error';
    }
}
