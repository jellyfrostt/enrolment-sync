<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use DateTimeImmutable;
use EnrolmentSync\Clock\Clock;
use EnrolmentSync\Csv\CsvFile;
use EnrolmentSync\Database\Database;
use EnrolmentSync\Database\Schema;
use EnrolmentSync\Exception\ConfigurationException;
use EnrolmentSync\Exception\CsvFormatException;
use EnrolmentSync\Exception\DatabaseException;
use EnrolmentSync\Exception\FileException;
use EnrolmentSync\Exception\ImportBusyException;
use EnrolmentSync\Exception\NoValidRowsException;
use EnrolmentSync\Exception\PreviewTokenException;
use EnrolmentSync\Validation\RowValidator;
use PDO;
use PDOException;

/**
 * The one entry point the CLI, HTTP API and MCP server use (ARCHITECTURE §1, §6).
 *
 * Both operations read the file once to hash it and take a private copy (CsvFile), then make
 * two passes over that copy (InFileIndex, then Planner), and stream every classified row to a
 * RowSink in file order; neither keeps the rows in memory. Apply plans everything first and
 * writes afterwards (PlannedWrites, ChangeWriter).
 */
final class ImportService
{
    /** Key of the transaction-level advisory lock that serialises applies. */
    public const int LOCK_KEY = 4_206_524_151;

    /** SQLSTATE of a lock wait that ran into lock_timeout. */
    private const string LOCK_NOT_AVAILABLE = '55P03';

    public function __construct(
        private readonly Database $database,
        private readonly Schema $schema,
        private readonly PreviewTokens $tokens,
        private readonly Clock $clock,
        private readonly int $lockTimeoutSeconds,
        private readonly int $maxFutureSkewSeconds = RowValidator::DEFAULT_MAX_FUTURE_SKEW_SECONDS,
        private readonly RemovalScanner $removalScanner = new RemovalScanner(),
    ) {
    }

    /**
     * Classifies the file against the database without writing anything (no tables, no log rows).
     * A database without the schema counts as empty. The token is issued for $origin: only an
     * apply from the same interface accepts it.
     *
     * @throws FileException|CsvFormatException|DatabaseException
     */
    public function preview(
        string $path,
        string $fileName,
        Origin $origin,
        RowSink $sink,
        ?RemovalSink $removals = null,
    ): PreviewSummary {
        $now = $this->clock->now();
        $validator = new RowValidator($now, $this->maxFutureSkewSeconds);
        $file = CsvFile::open($path, $fileName);
        $index = InFileIndex::build($file, $validator);

        return $this->database->readOnly(function (PDO $pdo) use (
            $file,
            $index,
            $validator,
            $fileName,
            $origin,
            $sink,
            $removals,
        ): PreviewSummary {
            $state = $this->schema->exists($pdo) ? new PostgresStoredState($pdo) : new EmptyStoredState();
            $revision = $state->revision();
            $counts = (new Planner($validator))->plan($file, $index, $state, null, $sink);
            $removalCount = $this->removalScanner->scan($index, $state, $removals, null);

            return new PreviewSummary(
                $fileName,
                $file->sha256(),
                $this->clock->now(),
                $index->totalRows(),
                $counts,
                $removalCount,
                $revision,
                $this->tokens->issue($file->sha256(), $revision, $origin),
                self::applyRefusal($index, $fileName),
            );
        });
    }

    /**
     * Makes the database match the file, in one transaction under the import lock.
     * The plan is recomputed inside the lock; a token, when given, must match the file and
     * the database revision it was issued for, and have been issued by a preview from $origin.
     * Creates the schema if it does not exist.
     *
     * @throws FileException|CsvFormatException|NoValidRowsException|DatabaseException
     * @throws ImportBusyException|PreviewTokenException|ConfigurationException
     */
    public function apply(
        string $path,
        string $fileName,
        Origin $origin,
        ?string $token,
        RowSink $sink,
        ?RemovalSink $removals = null,
    ): ApplyResult {
        $startedAt = $this->clock->now();
        $validator = new RowValidator($startedAt, $this->maxFutureSkewSeconds);
        $file = CsvFile::open($path, $fileName);
        $index = InFileIndex::build($file, $validator);
        $refusal = self::applyRefusal($index, $fileName);
        if ($refusal !== null) {
            throw $refusal;
        }

        return $this->database->transaction(
            function (PDO $pdo) use (
                $file,
                $index,
                $validator,
                $fileName,
                $origin,
                $token,
                $sink,
                $removals,
                $startedAt,
            ): ApplyResult {
                $this->acquireLock($pdo);
                $this->schema->create($pdo);
                $state = new PostgresStoredState($pdo);
                if ($token !== null) {
                    $this->tokens->verify($token, $file->sha256(), $state->revision(), $origin);
                }

                // Plan everything first, then write: every decision is made against committed
                // data (with statistics PostgreSQL can trust), none against half-written data.
                $writes = new PlannedWrites();
                $counts = (new Planner($validator))->plan($file, $index, $state, $writes, $sink);
                $removed = $this->removalScanner->scan($index, $state, $removals, $writes);
                if ((new ChangeWriter($pdo))->write($writes) > 0) {
                    $pdo->exec('UPDATE sync_state SET revision = revision + 1 WHERE id = 1');
                }
                $finishedAt = $this->clock->now();
                $runId = $this->recordRun($pdo, $startedAt, $finishedAt, $origin, $fileName, $file, $counts, $removed);

                return new ApplyResult(
                    $runId,
                    $finishedAt,
                    $index->totalRows(),
                    $counts,
                    $removed,
                    $state->revision(),
                );
            },
        );
    }

    /**
     * Why apply refuses this file, or null if it may run. Preview reports the same error, so the
     * refusal is visible before anyone tries to apply.
     *
     * The file is the source of truth for removals, so a file without a single row that can be
     * applied (a broken export) must not be allowed to delete everything else (ARCHITECTURE §4.2).
     */
    private static function applyRefusal(InFileIndex $index, string $fileName): ?NoValidRowsException
    {
        if ($index->winners() > 0) {
            return null;
        }

        return new NoValidRowsException(sprintf(
            'Cannot apply "%s": it has no valid rows that can be applied (invalid rows and rows in a role'
            . ' conflict do not count). Applying it would delete every stored enrolment that the file does'
            . ' not mention.',
            $fileName,
        ));
    }

    /**
     * Takes the transaction-level import lock, waiting at most lockTimeoutSeconds. Waiters queue
     * in PostgreSQL, so they get the lock in arrival order.
     */
    private function acquireLock(PDO $pdo): void
    {
        // lock_timeout = 0 means "wait forever" in PostgreSQL, so a timeout of 0 tries once instead.
        if ($this->lockTimeoutSeconds === 0) {
            $statement = $pdo->prepare('SELECT pg_try_advisory_xact_lock(?::bigint)::int');
            $statement->execute([self::LOCK_KEY]);
            if ((int) $statement->fetchColumn() !== 1) {
                throw self::busy();
            }

            return;
        }

        $pdo->exec(sprintf("SET LOCAL lock_timeout = '%ds'", $this->lockTimeoutSeconds));
        try {
            $pdo->prepare('SELECT pg_advisory_xact_lock(?::bigint)')->execute([self::LOCK_KEY]);
        } catch (PDOException $e) {
            throw $e->getCode() === self::LOCK_NOT_AVAILABLE ? self::busy() : $e;
        }
        // The timeout is only for the import lock, not for the locks the import itself takes.
        $pdo->exec('SET LOCAL lock_timeout TO DEFAULT');
    }

    private static function busy(): ImportBusyException
    {
        return new ImportBusyException('Another import is running. Try again when it has finished.');
    }

    private function recordRun(
        PDO $pdo,
        DateTimeImmutable $startedAt,
        DateTimeImmutable $finishedAt,
        Origin $origin,
        string $fileName,
        CsvFile $file,
        Counts $counts,
        int $removed,
    ): int {
        $statement = $pdo->prepare(<<<'SQL'
            INSERT INTO import_runs
                (started_at, finished_at, origin, file_name, file_sha256, counts, removed)
            VALUES (?, ?, ?, ?, ?, ?::jsonb, ?)
            RETURNING id
            SQL);
        $statement->execute([
            $startedAt->format('Y-m-d H:i:s.uP'),
            $finishedAt->format('Y-m-d H:i:s.uP'),
            $origin->value,
            $fileName,
            $file->sha256(),
            json_encode($counts->toArray(), JSON_THROW_ON_ERROR),
            $removed,
        ]);

        return (int) $statement->fetchColumn();
    }
}
