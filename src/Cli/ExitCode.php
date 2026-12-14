<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use EnrolmentSync\Exception\ConfigurationException;
use EnrolmentSync\Exception\CsvFormatException;
use EnrolmentSync\Exception\DatabaseException;
use EnrolmentSync\Exception\FileException;
use EnrolmentSync\Exception\ImportBusyException;
use EnrolmentSync\Exception\NoValidRowsException;
use EnrolmentSync\Exception\PreviewTokenException;
use Symfony\Component\Console\Exception\ExceptionInterface as ConsoleException;
use Throwable;

/**
 * CLI exit codes (ARCHITECTURE §8).
 */
final class ExitCode
{
    public const int OK = 0;
    public const int UNEXPECTED = 1;
    public const int INVALID_ARGUMENTS = 2;
    public const int FILE_ERROR = 3;
    public const int DATABASE_ERROR = 4;
    public const int CONCURRENT_IMPORT = 5;

    public static function for(Throwable $error): int
    {
        return match (true) {
            $error instanceof UsageException, $error instanceof ConsoleException => self::INVALID_ARGUMENTS,
            $error instanceof FileException,
            $error instanceof CsvFormatException,
            $error instanceof NoValidRowsException => self::FILE_ERROR,
            // The only settings the CLI needs are the database ones.
            $error instanceof DatabaseException, $error instanceof ConfigurationException => self::DATABASE_ERROR,
            $error instanceof ImportBusyException, $error instanceof PreviewTokenException => self::CONCURRENT_IMPORT,
            default => self::UNEXPECTED,
        };
    }
}
