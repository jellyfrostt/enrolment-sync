<?php

declare(strict_types=1);

namespace EnrolmentSync\Exception;

/**
 * The preview token is malformed or its signature does not match.
 */
final class InvalidPreviewTokenException extends PreviewTokenException
{
    public function errorCode(): string
    {
        return 'invalid_token';
    }
}
