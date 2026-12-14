<?php

declare(strict_types=1);

namespace EnrolmentSync\Exception;

/**
 * The preview token expired, or the file or the database changed since the preview.
 */
final class OutdatedPreviewException extends PreviewTokenException
{
    public function errorCode(): string
    {
        return 'outdated_preview';
    }
}
