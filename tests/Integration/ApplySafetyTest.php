<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Database\Database;
use EnrolmentSync\Exception\ExpiredPreviewException;
use EnrolmentSync\Exception\ImportBusyException;
use EnrolmentSync\Exception\InvalidPreviewTokenException;
use EnrolmentSync\Exception\OutdatedPreviewException;
use EnrolmentSync\Import\ImportService;
use EnrolmentSync\Import\Origin;
use EnrolmentSync\Tests\Support\CliProcess;
use EnrolmentSync\Tests\Support\CollectingSink;
use EnrolmentSync\Tests\Support\CsvBuilder;
use EnrolmentSync\Tests\Support\IntegrationTestCase;

/**
 * Preview tokens, the import lock and the schema behaviour of preview and apply.
 */
final class ApplySafetyTest extends IntegrationTestCase
{
    private const string HELD_ADVISORY_LOCKS = 'SELECT count(*) FROM pg_locks'
        . " WHERE locktype = 'advisory' AND granted"
        . ' AND database = (SELECT oid FROM pg_database WHERE datname = current_database())';

    public function testPreviewWithoutSchemaIssuesATokenForRevisionZeroAndCreatesNothing(): void
    {
        $file = $this->temporaryFile(CsvBuilder::csv([[]]));

        $summary = $this->service()->preview($file, 'x.csv', Origin::Api, new CollectingSink());

        self::assertSame(0, $summary->revision);
        self::assertNotNull($summary->token);
        self::assertSame(hash_file('sha256', $file), $summary->fileSha256);
        self::assertSame(1, $summary->totalRows);
        self::assertSame([], $this->existingTables());
    }

    public function testApplyWithThePreviewTokenCreatesTheSchemaAndApplies(): void
    {
        $file = $this->temporaryFile(CsvBuilder::csv([[]]));
        $token = $this->service()->preview($file, 'x.csv', Origin::Api, new CollectingSink())->token;
        self::assertNotNull($token);

        $result = $this->service()->apply($file, 'x.csv', Origin::Api, $token->value, new CollectingSink());

        self::assertSame(1, $result->counts->toArray()['actions']['create']);
        self::assertSame(1, $result->revision);
        self::assertSame('api', $this->scalar('SELECT origin FROM import_runs'));
    }

    public function testTokenIsRefusedOnceTheDatabaseHasChanged(): void
    {
        $file = $this->temporaryFile(CsvBuilder::csv([[]]));
        $token = $this->service()->preview($file, 'x.csv', Origin::Api, new CollectingSink())->token;
        self::assertNotNull($token);
        $this->apply(CsvBuilder::csv([['email' => 'someone@example.com']]));

        $this->expectException(OutdatedPreviewException::class);

        $this->service()->apply($file, 'x.csv', Origin::Api, $token->value, new CollectingSink());
    }

    public function testTokenForAnotherFileIsRefused(): void
    {
        $file = $this->temporaryFile(CsvBuilder::csv([[]]));
        $token = $this->service()->preview($file, 'x.csv', Origin::Mcp, new CollectingSink())->token;
        self::assertNotNull($token);
        $other = $this->temporaryFile(CsvBuilder::csv([['email' => 'other@example.com']]));

        $this->expectException(OutdatedPreviewException::class);

        $this->service()->apply($other, 'x.csv', Origin::Mcp, $token->value, new CollectingSink());
    }

    public function testExpiredAndForgedTokensAreRefused(): void
    {
        $file = $this->temporaryFile(CsvBuilder::csv([[]]));
        $token = $this->service()->preview($file, 'x.csv', Origin::Api, new CollectingSink())->token;
        self::assertNotNull($token);

        try {
            $this->service()->apply($file, 'x.csv', Origin::Api, $token->value . 'x', new CollectingSink());
            self::fail('A forged token must be refused.');
        } catch (InvalidPreviewTokenException) {
        }
        $this->clock->advance('+31 minutes');
        $this->expectException(ExpiredPreviewException::class);

        $this->service()->apply($file, 'x.csv', Origin::Api, $token->value, new CollectingSink());
    }

    public function testRefusedApplyWritesNothing(): void
    {
        $file = $this->temporaryFile(CsvBuilder::csv([[]]));
        try {
            $this->service()->apply($file, 'x.csv', Origin::Api, 'garbage', new CollectingSink());
        } catch (InvalidPreviewTokenException) {
        }

        // The schema creation was rolled back together with everything else.
        self::assertSame([], $this->existingTables());
    }

    public function testApplyGivesUpWhenAnotherImportHoldsTheLock(): void
    {
        $other = (new Database(self::config()->database))->pdo();
        $other->exec('BEGIN');
        $other->exec(sprintf('SELECT pg_advisory_xact_lock(%d)', ImportService::LOCK_KEY));

        try {
            $started = hrtime(true);
            $this->service(lockTimeoutSeconds: 1)->apply(
                $this->temporaryFile(CsvBuilder::csv([[]])),
                'x.csv',
                Origin::Cli,
                null,
                new CollectingSink(),
            );
            self::fail('Apply should not get the lock.');
        } catch (ImportBusyException $e) {
            self::assertSame('Another import is running. Try again when it has finished.', $e->getMessage());
            self::assertGreaterThanOrEqual(1.0, (hrtime(true) - $started) / 1e9, 'it retried for the timeout');
        } finally {
            $other->exec('ROLLBACK');
        }
        self::assertSame([], $this->existingTables());
    }

    public function testLockTimeoutZeroGivesUpAtOnce(): void
    {
        // PostgreSQL's lock_timeout = 0 means "wait forever"; IMPORT_LOCK_TIMEOUT=0 must not.
        $holder = $this->holdImportLockInAnotherProcess(seconds: 3);

        try {
            $started = hrtime(true);
            $this->service(lockTimeoutSeconds: 0)->apply(
                $this->temporaryFile(CsvBuilder::csv([[]])),
                'x.csv',
                Origin::Cli,
                null,
                new CollectingSink(),
            );
            self::fail('Apply should not get the lock.');
        } catch (ImportBusyException) {
            self::assertLessThan(1.0, (hrtime(true) - $started) / 1e9, 'it did not wait');
        } finally {
            $holder->wait();
        }
    }

    public function testPreviewTakesNoLock(): void
    {
        $this->apply(CsvBuilder::csv([[]]));
        $other = (new Database(self::config()->database))->pdo();
        $other->exec('BEGIN');
        $other->exec(sprintf('SELECT pg_advisory_xact_lock(%d)', ImportService::LOCK_KEY));

        $sink = $this->preview(CsvBuilder::csv([[]]));

        $other->exec('ROLLBACK');
        self::assertSame(['1 unchanged ok'], $sink->summary());
    }

    private function holdImportLockInAnotherProcess(int $seconds): CliProcess
    {
        $database = self::config()->database;
        $holder = new CliProcess([PHP_BINARY, '-r', sprintf(
            '$pdo = new PDO(%s, %s, %s); $pdo->exec("BEGIN");'
            . ' $pdo->query("SELECT pg_advisory_xact_lock(%d)"); sleep(%d);',
            var_export($database->dsn(), true),
            var_export($database->user, true),
            var_export($database->password, true),
            ImportService::LOCK_KEY,
            $seconds,
        )], self::environment());
        $deadline = hrtime(true) + 5_000_000_000;
        while ($this->intScalar(self::HELD_ADVISORY_LOCKS) === 0) {
            self::assertLessThan($deadline, hrtime(true), 'the other process did not take the lock');
            usleep(20_000);
        }

        return $holder;
    }
}
