<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Memory;

use EnrolmentSync\Tests\Support\CliResult;
use EnrolmentSync\Tests\Support\IntegrationTestCase;

/**
 * The brief's load requirement: a 200,000-row messy file with memory_limit=128M, as a dry run
 * against an empty database, as a real apply, and as a dry run against the populated database.
 * Slow (minutes), so it is its own suite: composer test:memory.
 *
 * Peak memory and wall time of each run are printed to stderr.
 */
final class LargeFileTest extends IntegrationTestCase
{
    private const int ROWS = 200_000;

    public function testTwoHundredThousandRowsWithin128Megabytes(): void
    {
        $file = $this->temporaryFile('');
        exec(sprintf(
            '%s %s --rows=%d --messy --seed=2027 --out=%s',
            PHP_BINARY,
            escapeshellarg(dirname(__DIR__) . '/bin/generate-csv.php'),
            self::ROWS,
            escapeshellarg($file),
        ));

        $dryRun = $this->run128('dry run, empty database', ['--dry-run', '--format=json'], $file);
        self::assertSame(self::ROWS, substr_count($dryRun->stdout, '{"line":'));
        self::assertStringEndsWith("]}\n", $dryRun->stdout);
        self::assertSame([], $this->existingTables());

        $apply = $this->run128('apply', ['--format=json'], $file);
        $created = substr_count($apply->stdout, '"action":"create"');
        self::assertGreaterThan(180_000, $created);
        self::assertSame($created, $this->intScalar('SELECT count(*) FROM enrolments'));

        $again = $this->run128('dry run, populated database', ['--dry-run', '--format=json'], $file);
        self::assertSame(0, substr_count($again->stdout, '"action":"create"'));
        self::assertSame($created, substr_count($again->stdout, '"action":"unchanged"'));
    }

    /**
     * @param list<string> $options
     */
    private function run128(string $label, array $options, string $file): CliResult
    {
        $result = self::startCli(['import', '--file', $file, '-v', ...$options], [], ['-d', 'memory_limit=128M'])
            ->wait();
        self::assertSame(0, $result->exitCode, $label . ': ' . $result->stderr);
        self::assertMatchesRegularExpression('/^Peak memory: [\d.]+ MiB, time: [\d.]+ s$/m', $result->stderr);
        fwrite(STDERR, sprintf("\n%s: %s", $label, trim($result->stderr)));

        return $result;
    }
}
