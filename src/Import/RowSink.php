<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * Receives every classified row, in file order, while the import streams through the file.
 */
interface RowSink
{
    public function accept(PlannedRow $row): void;
}
