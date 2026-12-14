<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * Which adapter started an apply; recorded in the import_runs audit row.
 */
enum Origin: string
{
    case Cli = 'cli';
    case Api = 'api';
    case Mcp = 'mcp';
}
