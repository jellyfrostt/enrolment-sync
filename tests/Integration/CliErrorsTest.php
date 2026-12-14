<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Tests\Support\CliResult;
use EnrolmentSync\Tests\Support\CsvBuilder;
use EnrolmentSync\Tests\Support\IntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Every expected failure: the documented exit code, one line on stderr, nothing on stdout.
 */
final class CliErrorsTest extends IntegrationTestCase
{
    /**
     * @return iterable<string, array{list<string>, int, string}>
     */
    public static function failures(): iterable
    {
        yield 'missing --file' => [['import', '--dry-run'], 2, 'The --file option is required'];
        yield '--file without a value' => [['import', '--file'], 2, 'requires a value'];
        yield 'unknown option' => [['import', '--file', 'x.csv', '--colour'], 2, 'does not exist'];
        yield 'bad --format' => [['import', '--file', 'x.csv', '--format=xml'], 2, '--format must be "text" or "json"'];
        yield 'unknown command' => [['impor'], 2, 'impor'];
        yield 'rejects path in a missing directory' => [
            ['import', '--file', 'sample/enrolments_sample.csv', '--rejects=/nonexistent/dir/r.csv'], 2, 'Cannot write',
        ];
        yield 'nonexistent file' => [['import', '--file', '/nonexistent.csv', '--dry-run'], 3, 'does not exist'];
        yield 'directory' => [['import', '--file', '/tmp', '--dry-run'], 3, 'is a directory'];
        yield 'device' => [['import', '--file', '/dev/null', '--dry-run'], 3, '"/dev/null" is not a regular file'];
        yield '--file twice' => [
            ['import', '--file', 'sample/enrolments_sample.csv', '--file', 'x.csv', '--dry-run'],
            2,
            '--file was given more than once',
        ];
        yield '--rejects is the input file, which does not exist' => [
            ['import', '--file', 'missing.csv', '--dry-run', '--rejects=./missing.csv'], 2, 'is the input file',
        ];
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('failures')]
    public function testArgumentAndFileErrors(array $arguments, int $exitCode, string $message): void
    {
        $this->assertFailure(self::runCli($arguments), $exitCode, $message);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function brokenFiles(): iterable
    {
        yield 'zero bytes' => ['', 'is empty'];
        yield 'missing column' => ["email,first_name\na@example.com,Ana\n", 'Missing required column(s)'];
        yield 'duplicate column' => [CsvBuilder::HEADER . ",mail\n", 'both map to email'];
        yield 'unterminated quote' => [CsvBuilder::HEADER . "\n\"a@example.com,Ana\n", 'starting on line 2'];
    }

    #[DataProvider('brokenFiles')]
    public function testBrokenFilesExitWithThree(string $contents, string $message): void
    {
        $result = self::runCli(['import', '--file', $this->temporaryFile($contents), '--dry-run', '--format=json']);

        $this->assertFailure($result, 3, $message);
    }

    public function testApplyOfAFileWithoutValidRowsExitsWithThree(): void
    {
        $result = self::runCli(['import', '--file', $this->temporaryFile(CsvBuilder::HEADER . "\n")]);

        $this->assertFailure($result, 3, 'no valid rows');
    }

    public function testUnreachableDatabaseExitsWithFour(): void
    {
        $result = self::runCli(
            ['import', '--file', 'sample/enrolments_sample.csv', '--dry-run', '--format=json'],
            ['DB_HOST' => 'no-such-host.invalid'],
        );

        $this->assertFailure($result, 4, 'Cannot connect to the database');
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function badConfiguration(): iterable
    {
        yield 'missing database settings' => [['DB_HOST' => '', 'DB_USER' => ''], 'set DB_HOST, DB_USER'];
        yield 'MAX_FUTURE_SKEW not a number' => [['MAX_FUTURE_SKEW' => 'abc'], 'MAX_FUTURE_SKEW must be an integer'];
        yield 'negative IMPORT_LOCK_TIMEOUT' => [['IMPORT_LOCK_TIMEOUT' => '-1'], 'IMPORT_LOCK_TIMEOUT must be'];
    }

    /**
     * @param array<string, string> $env
     */
    #[DataProvider('badConfiguration')]
    public function testConfigurationErrorsExitWithTwo(array $env, string $message): void
    {
        $result = self::runCli(['import', '--file', 'sample/enrolments_sample.csv', '--dry-run'], $env);

        $this->assertFailure($result, 2, $message);
    }

    public function testAMissingFileIsReportedBeforeTheConfiguration(): void
    {
        $result = self::runCli(['import', '--file', '/nonexistent.csv', '--dry-run'], ['DB_HOST' => '']);

        $this->assertFailure($result, 3, 'does not exist');
    }

    public function testRejectsPointingAtTheInputNeverTouchesIt(): void
    {
        $csv = CsvBuilder::csv([['email' => 'bad']]);
        $file = $this->temporaryFile($csv);
        $sameFile = dirname($file) . '/../' . basename(dirname($file)) . '/' . basename($file);

        $result = self::runCli(['import', '--file', $file, '--dry-run', '--rejects=' . $sameFile]);

        $this->assertFailure($result, 2, 'is the input file');
        self::assertSame($csv, file_get_contents($file));
    }

    public function testARejectsFileThatCannotBeWrittenAfterTheImportIsAWarning(): void
    {
        $result = self::runCli(['import', '--file', 'sample/enrolments_sample.csv', '--rejects=/dev/full']);

        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertStringStartsWith('Import applied', $result->stdout);
        self::assertStringStartsWith('warning: the import was applied, but the rejects file', $result->stderr);
        self::assertGreaterThan(0, $this->intScalar('SELECT count(*) FROM enrolments'));
    }

    public function testLockedImportExitsWithFive(): void
    {
        $this->createSchema();
        $this->pdo()->exec('BEGIN');
        $this->pdo()->exec('SELECT pg_advisory_xact_lock(4206524151)');

        $result = self::runCli(['import', '--file', 'sample/enrolments_sample.csv'], ['IMPORT_LOCK_TIMEOUT' => '0']);

        $this->pdo()->exec('ROLLBACK');
        $this->assertFailure($result, 5, 'Another import is running');
    }

    public function testRejectsFileIsWrittenNextToTheReport(): void
    {
        $rejects = $this->temporaryFile('', '.rejects.csv');

        $result = self::runCli([
            'import', '--file', 'sample/enrolments_sample.csv', '--dry-run', '--rejects=' . $rejects,
        ]);

        self::assertSame(0, $result->exitCode, $result->stderr);
        $lines = explode("\r\n", trim((string) file_get_contents($rejects)));
        self::assertCount(5, $lines);
        self::assertStringStartsWith("\xEF\xBB\xBF\"email\",\"first_name\"", $lines[0]);
        self::assertStringEndsWith(
            '"notes","_line","_physical_line","_action","_reason","_message","_extra_fields"',
            $lines[0],
        );
        self::assertStringStartsWith('"john@example.com@example.com","Mei"', $lines[1]);
        self::assertStringContainsString('"5","6","skip","invalid_email"', $lines[1]);
    }

    private function assertFailure(CliResult $result, int $exitCode, string $message): void
    {
        self::assertSame($exitCode, $result->exitCode, $result->stderr);
        self::assertSame('', $result->stdout, 'nothing on stdout when the command fails');
        self::assertStringStartsWith('error: ', $result->stderr);
        self::assertStringContainsString($message, $result->stderr);
        self::assertSame(1, substr_count($result->stderr, "\n"), 'exactly one line on stderr: ' . $result->stderr);
    }
}
