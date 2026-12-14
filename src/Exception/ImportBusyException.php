<?php

declare(strict_types=1);

namespace EnrolmentSync\Exception;

/**
 * Another import holds the import lock (CLI exit 5, HTTP 409).
 */
final class ImportBusyException extends SyncException
{
    public function errorCode(): string
    {
        return 'import_locked';
    }
}
