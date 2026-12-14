<?php

/**
 * Writes a realistic enrolment CSV for load and concurrency tests:
 *
 *     php tests/bin/generate-csv.php --rows=200000 [--messy] [--seed=1] [--out=file.csv]
 *
 * See EnrolmentSync\Tests\Support\EnrolmentCsvGenerator for what --messy puts in the file.
 */

declare(strict_types=1);

use EnrolmentSync\Tests\Support\EnrolmentCsvGenerator;

require __DIR__ . '/../../vendor/autoload.php';

$options = getopt('', ['rows:', 'messy', 'seed:', 'out:']);
$rows = (int) ($options['rows'] ?? 1000);
$out = fopen(is_string($options['out'] ?? null) ? $options['out'] : 'php://stdout', 'wb');
if ($out === false || $rows < 1) {
    fwrite(STDERR, "usage: generate-csv.php --rows=N [--messy] [--seed=N] [--out=file]\n");
    exit(2);
}

(new EnrolmentCsvGenerator())->write($out, $rows, isset($options['messy']), (int) ($options['seed'] ?? 1));
