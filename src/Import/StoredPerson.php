<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final readonly class StoredPerson
{
    public function __construct(
        public string $firstName,
        public string $lastName,
        public int $sourceUpdatedAt,
    ) {
    }
}
