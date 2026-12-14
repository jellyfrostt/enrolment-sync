<?php

declare(strict_types=1);

namespace EnrolmentSync\Clock;

use DateTimeImmutable;

/**
 * Source of "now", injected so tests can control token expiry and audit timestamps.
 */
interface Clock
{
    public function now(): DateTimeImmutable;
}
