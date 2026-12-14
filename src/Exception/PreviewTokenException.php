<?php

declare(strict_types=1);

namespace EnrolmentSync\Exception;

/**
 * The preview token given to apply was not accepted (CLI exit 5, HTTP 409).
 */
abstract class PreviewTokenException extends SyncException
{
}
