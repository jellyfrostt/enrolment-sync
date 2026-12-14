<?php

declare(strict_types=1);

namespace EnrolmentSync\Exception;

use RuntimeException;

/**
 * Base class for every expected failure of the import core.
 *
 * The message is meant for humans (CLI stderr, API error body); adapters map the concrete
 * class to an exit code or HTTP status and never show a stack trace for these.
 */
abstract class SyncException extends RuntimeException
{
    /** A stable machine-readable code for API error bodies, e.g. "file_error". */
    abstract public function errorCode(): string;
}
