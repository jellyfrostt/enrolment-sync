<?php

declare(strict_types=1);

namespace EnrolmentSync\Validation;

/**
 * A row that passed validation, with every value normalised. Timestamps are UTC microseconds.
 * $futureWarning is set when source_updated_at lies further in the future than MAX_FUTURE_SKEW:
 * the row is still valid, but its message carries the warning.
 */
final readonly class ValidRow
{
    public function __construct(
        public string $email,
        public string $firstName,
        public string $lastName,
        public string $courseCode,
        public string $role,
        public int $startsAt,
        public int $endsAt,
        public string $status,
        public int $sourceUpdatedAt,
        public ?string $futureWarning = null,
    ) {
    }
}
