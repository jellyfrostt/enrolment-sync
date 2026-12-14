<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * Receives each removal (stored enrolment absent from the file), ordered by email and course.
 */
interface RemovalSink
{
    public function accept(Removal $removal): void;
}
