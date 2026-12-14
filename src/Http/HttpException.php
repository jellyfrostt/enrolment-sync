<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use RuntimeException;

/**
 * An expected failure found by the HTTP adapter itself (bad request, unknown id, ...).
 * Like SyncException it carries an ARCHITECTURE §9 error code; the Kernel maps it to a status.
 */
final class HttpException extends RuntimeException
{
    private function __construct(private readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }

    public static function invalidRequest(string $message): self
    {
        return new self('invalid_request', $message);
    }

    public static function notFound(string $message = 'Not found.'): self
    {
        return new self('not_found', $message);
    }

    public static function alreadyApplied(): self
    {
        return new self('already_applied', 'This preview has already been applied. Upload the file again.');
    }

    public static function fileTooLarge(): self
    {
        return new self('file_too_large', 'The file is larger than the server accepts.');
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }
}
