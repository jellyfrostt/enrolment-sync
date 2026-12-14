<?php

declare(strict_types=1);

namespace EnrolmentSync\Domain;

/**
 * What an import does (or did) with one data row.
 */
enum Action: string
{
    case Create = 'create';
    case Update = 'update';
    case Unchanged = 'unchanged';
    case Skip = 'skip';
    case Conflict = 'conflict';

    /** Skipped and conflicting rows are the ones a human has to fix (rejects.csv). */
    public function needsAttention(): bool
    {
        return $this === self::Skip || $this === self::Conflict;
    }
}
