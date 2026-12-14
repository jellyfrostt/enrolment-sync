<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Csv\CsvRecord;
use EnrolmentSync\Validation\ValidRow;

/**
 * An in-file winner waiting for its chunk's database lookup.
 */
final readonly class PendingWinner
{
    public function __construct(
        public CsvRecord $record,
        public ValidRow $row,
        public bool $isNameSource,
    ) {
    }
}
