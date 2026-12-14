<?php

declare(strict_types=1);

namespace EnrolmentSync;

use Closure;
use ErrorException;

/**
 * Installed by the entry points (bin/sync, bin/mcp, public/index.php): a PHP warning or notice
 * becomes an ErrorException, so a failed call can never pass unnoticed as an ordinary return
 * value such as false. A warning silenced with @ is left alone, because that code checks the
 * result itself (see LineReader::fill).
 */
final class ErrorHandler
{
    /** Errors that end the script at once: no catch block or error handler ever sees them. */
    private const int FATAL = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;

    /** Freed before $handler runs, so that a script that ran out of memory has room to report it. */
    private const int RESERVED_MEMORY_BYTES = 256 * 1024;

    public static function install(): void
    {
        set_error_handler(self::handle(...), E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE);
    }

    /**
     * Calls $handler at shutdown if the script ended with a fatal error, such as the memory or
     * execution time limit.
     *
     * @param Closure(array{type: int, message: string, file: string, line: int}): void $handler
     */
    public static function onFatalError(Closure $handler): void
    {
        $reserved = str_repeat("\0", self::RESERVED_MEMORY_BYTES);
        register_shutdown_function(static function () use (&$reserved, $handler): void {
            $reserved = null;
            $error = error_get_last();
            if ($error !== null && ($error['type'] & self::FATAL) !== 0) {
                $handler($error);
            }
        });
    }

    /**
     * @throws ErrorException
     */
    public static function handle(int $severity, string $message, string $file, int $line): bool
    {
        if ((error_reporting() & $severity) === 0) {
            return false; // silenced with @: PHP records it for error_get_last()
        }

        throw new ErrorException($message, 0, $severity, $file, $line);
    }
}
