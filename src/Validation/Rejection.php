<?php

declare(strict_types=1);

namespace EnrolmentSync\Validation;

use EnrolmentSync\Domain\Reason;

/**
 * A row that failed validation: one reason (by precedence) and every problem found.
 * The key fields are best-effort normalised values, for display and removal protection.
 */
final readonly class Rejection
{
    /**
     * @param list<string> $messages
     */
    public function __construct(
        public Reason $reason,
        public array $messages,
        public ?string $email,
        public ?string $courseCode,
        public ?string $role,
    ) {
    }

    public function message(): string
    {
        return implode('; ', $this->messages);
    }
}
