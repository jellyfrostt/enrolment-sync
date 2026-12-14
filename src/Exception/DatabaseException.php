<?php

declare(strict_types=1);

namespace EnrolmentSync\Exception;

/**
 * The database is unreachable or a query failed (CLI exit 4).
 */
final class DatabaseException extends SyncException
{
    public function errorCode(): string
    {
        return 'database_unavailable';
    }
}
