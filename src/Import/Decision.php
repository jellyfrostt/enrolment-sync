<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Domain\Action;
use EnrolmentSync\Domain\Reason;

/**
 * Rule 4's verdict for an in-file winner: how the row is reported and what apply writes.
 */
final readonly class Decision
{
    /**
     * @param list<Change> $changes
     */
    public function __construct(
        public Action $action,
        public Reason $reason,
        public ?string $message,
        public array $changes,
        public bool $writesEnrolment,
        public bool $writesPerson,
    ) {
    }
}
