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
use EnrolmentSync\Tests\Support\CollectingSink;
use EnrolmentSync\Tests\Support\CsvBuilder;
use EnrolmentSync\Tests\Support\IntegrationTestCase;

/**
 * Preview tokens, the import lock and the schema behaviour of preview and apply.
 */
final class ApplySafetyTest extends IntegrationTestCase
{
    public function testPreviewWithoutSchemaIssuesATokenForRevisionZeroAndCreatesNothing(): void
    {
        $file = $this->temporaryFile(CsvBuilder::csv([[]]));

        $summary = $this->service()->preview($file, 'x.csv', new CollectingSink());

        self::assertSame(0, $summary->revision);
        self::assertNotNull($summary->token);
        self::assertSame(hash_file('sha256', $file), $summary->fileSha256);
        self::assertSame(1, $summary->totalRows);
        self::assertSame([], $this->existingTables());
    }

    public function testApplyWithThePreviewTokenCreatesTheSchemaAndApplies(): void
    {
        $file = $this->temporaryFile(CsvBuilder::csv([[]]));
        $token = $this->service()->preview($file, 'x.csv', new CollectingSink())->token;
        self::assertNotNull($token);

        $result = $this->service()->apply($file, 'x.csv', Origin::Api, $token->value, new CollectingSink());

        self::assertSame(1, $result->counts->toArray()['actions']['create']);
        self::assertSame(1, $result->revision);
        self::assertSame('api', $this->scalar('SELECT origin FROM import_runs'));
    }

    public function testTokenIsRefusedOnceTheDatabaseHasChanged(): void
    {
        $file = $this->temporaryFile(CsvBuilder::csv([[]]));
        $token = $this->service()->preview($file, 'x.csv', new CollectingSink())->token;
        self::assertNotNull($token);
        $this->apply(CsvBuilder::csv([['email' => 'someone@example.com']]));

        $this->expectException(OutdatedPreviewException::class);

        $this->service()->apply($file, 'x.csv', Origin::Api, $token->value, new CollectingSink());
    }

    public function testTokenForAnotherFileIsRefused(): void
    {
        $file = $this->temporaryFile(CsvBuilder::csv([[]]));
        $token = $this->service()->preview($file, 'x.csv', new CollectingSink())->token;
        self::assertNotNull($token);
        $other = $this->temporaryFile(CsvBuilder::csv([['email' => 'other@example.com']]));

        $this->expectException(OutdatedPreviewException::class);

        $this->service()->apply($other, 'x.csv', Origin::Mcp, $token->value, new CollectingSink());
    }

    public function testExpiredAndForgedTokensAreRefused(): void
    {
        $file = $this->temporaryFile(CsvBuilder::csv([[]]));
        $token = $this->service()->preview($file, 'x.csv', new CollectingSink())->token;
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
}
