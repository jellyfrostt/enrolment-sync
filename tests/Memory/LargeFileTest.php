<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Memory;

use EnrolmentSync\Tests\Support\CliResult;
use EnrolmentSync\Tests\Support\CsvBuilder;
use EnrolmentSync\Tests\Support\IntegrationTestCase;

/**
 * The brief's load requirement: 200,000-row files with memory_limit=128M, as dry runs and real
 * applies. Slow (minutes), so it is its own suite: composer test:memory.
 *
 * Peak memory and wall time of each run are printed to stderr. Every run must finish within
 * MAX_SECONDS, a generous bound: these runs take well under a minute or two each.
 */
final class LargeFileTest extends IntegrationTestCase
{
    private const int ROWS = 200_000;
    private const float MAX_SECONDS = 300.0;

    public function testTwoHundredThousandMessyRowsWithin128Megabytes(): void
    {
        $file = $this->generate('--messy --seed=2027');

        $dryRun = $this->run128('messy, dry run, empty database', ['--dry-run', '--format=json'], $file);
        self::assertSame(self::ROWS, substr_count($dryRun->stdout, '{"line":'));
        self::assertStringEndsWith("]}\n", $dryRun->stdout);
        self::assertSame([], $this->existingTables());

        $apply = $this->run128('messy, apply', ['--format=json'], $file);
        $created = substr_count($apply->stdout, '"action":"create"');
        self::assertGreaterThan(180_000, $created);
        self::assertSame($created, $this->intScalar('SELECT count(*) FROM enrolments'));

        $again = $this->run128('messy, dry run, populated database', ['--dry-run', '--format=json'], $file);
        self::assertSame(0, substr_count($again->stdout, '"action":"create"'));
        self::assertSame($created, substr_count($again->stdout, '"action":"unchanged"'));
    }

    /**
     * Regression: this apply took 27 minutes. Writing into a nearly empty table in one transaction
     * left PostgreSQL planning with "the table is empty" statistics (see ChangeWriter).
     */
    public function testThreeCoursesPerPersonIntoANearlyEmptyDatabase(): void
    {
        $this->apply(CsvBuilder::csv([['email' => 'seed@example.com']]));
        $this->pdo()->exec('VACUUM ANALYZE people');
        $this->pdo()->exec('VACUUM ANALYZE enrolments');
        $file = $this->generate('--courses-per-person=3');

        $this->run128('3 courses per person, dry run, nearly empty database', ['--dry-run', '--format=json'], $file);
        $apply = $this->run128('3 courses per person, apply', ['--format=json'], $file);
        self::assertSame(self::ROWS, substr_count($apply->stdout, '"action":"create"'));
        self::assertSame(self::ROWS, $this->intScalar('SELECT count(*) FROM enrolments'));
        self::assertSame(66_668, $this->intScalar('SELECT count(*) FROM people'), 'the seed person is kept');

        $again = $this->run128('3 courses per person, dry run, populated', ['--dry-run', '--format=json'], $file);
        self::assertSame(self::ROWS, substr_count($again->stdout, '"action":"unchanged"'));
    }

    /** Every email and course code as long as validation allows, and all of them different. */
    public function testLongKeysWithin128Megabytes(): void
    {
        $file = $this->generate('--courses-per-person=1 --long-keys');

        $dryRun = $this->run128('long keys, dry run, empty database', ['--dry-run', '--format=json'], $file);
        self::assertSame(self::ROWS, substr_count($dryRun->stdout, '"action":"create"'));
    }

    private function generate(string $options): string
    {
        $file = $this->temporaryFile('');
        exec(sprintf(
            '%s %s --rows=%d %s --out=%s',
            PHP_BINARY,
            escapeshellarg(dirname(__DIR__) . '/bin/generate-csv.php'),
            self::ROWS,
            $options,
            escapeshellarg($file),
        ));

        return $file;
    }

    /**
     * @param list<string> $options
     */
    private function run128(string $label, array $options, string $file): CliResult
    {
        $result = self::startCli(['import', '--file', $file, '-v', ...$options], [], ['-d', 'memory_limit=128M'])
            ->wait();
        self::assertSame(0, $result->exitCode, $label . ': ' . $result->stderr);
        self::assertMatchesRegularExpression('/^Peak memory: [\d.]+ MiB, time: ([\d.]+) s$/m', $result->stderr);
        fwrite(STDERR, sprintf("\n%s: %s", $label, trim($result->stderr)));
        preg_match('/time: ([\d.]+) s$/m', $result->stderr, $time);
        self::assertLessThan(self::MAX_SECONDS, (float) ($time[1] ?? INF), $label . ' took too long');

        return $result;
    }
}
