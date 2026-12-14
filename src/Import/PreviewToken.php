<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use DateTimeImmutable;

final readonly class PreviewToken
{
    public function __construct(
        public string $value,
        public DateTimeImmutable $expiresAt,
    ) {
    }
}
