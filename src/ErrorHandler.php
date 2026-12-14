<?php

declare(strict_types=1);

namespace EnrolmentSync;

use ErrorException;

/**
 * Installed by the entry points (bin/sync, bin/mcp, public/index.php): a PHP warning or notice
 * becomes an ErrorException, so a failed call can never pass unnoticed as an ordinary return
 * value such as false. A warning silenced with @ is left alone, because that code checks the
 * result itself (see LineReader::fill).
 */
final class ErrorHandler
{
    public static function install(): void
    {
        set_error_handler(self::handle(...), E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE);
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
