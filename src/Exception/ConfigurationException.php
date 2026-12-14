<?php

declare(strict_types=1);

namespace EnrolmentSync\Exception;

/**
 * A required setting (environment variable) is missing or invalid.
 */
final class ConfigurationException extends SyncException
{
    public function errorCode(): string
    {
        return 'configuration_error';
    }
}
