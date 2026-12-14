<?php

declare(strict_types=1);

namespace EnrolmentSync\Exception;

/**
 * The preview token's expiry has passed (CLI exit 5, HTTP 409).
 */
final class ExpiredPreviewException extends PreviewTokenException
{
    public function errorCode(): string
    {
        return 'preview_expired';
    }
}
