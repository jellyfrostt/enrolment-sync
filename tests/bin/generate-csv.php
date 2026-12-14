<?php

/**
 * Writes a realistic enrolment CSV for load and concurrency tests:
 *
 *     php tests/bin/generate-csv.php --rows=200000 [--messy] [--seed=1] [--out=file.csv]
 *     php tests/bin/generate-csv.php --rows=200000 --courses-per-person=3 [--long-keys] [--out=file.csv]
 *
 * See EnrolmentSync\Tests\Support\EnrolmentCsvGenerator for what --messy puts in the file, and
 * for the grouped shape (--courses-per-person: each person's courses on consecutive lines).
 */

declare(strict_types=1);

use EnrolmentSync\Tests\Support\EnrolmentCsvGenerator;

require __DIR__ . '/../../vendor/autoload.php';

$options = getopt('', ['rows:', 'messy', 'seed:', 'out:', 'courses-per-person:', 'long-keys']);
$rows = (int) ($options['rows'] ?? 1000);
$out = fopen(is_string($options['out'] ?? null) ? $options['out'] : 'php://stdout', 'wb');
if ($out === false || $rows < 1) {
    fwrite(STDERR, "usage: generate-csv.php --rows=N [--messy] [--seed=N] [--courses-per-person=N [--long-keys]]"
        . " [--out=file]\n");
    exit(2);
}

$generator = new EnrolmentCsvGenerator();
if (isset($options['courses-per-person'])) {
    $generator->writeGrouped($out, $rows, max(1, (int) $options['courses-per-person']), isset($options['long-keys']));
} else {
    $generator->write($out, $rows, isset($options['messy']), (int) ($options['seed'] ?? 1));
}
