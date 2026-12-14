<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use InvalidArgumentException;

/**
 * Invalid command-line arguments (exit code 2).
 */
final class UsageException extends InvalidArgumentException
{
}
