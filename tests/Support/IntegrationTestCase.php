<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

use DateTimeImmutable;
use EnrolmentSync\Config\Config;
use EnrolmentSync\Database\Database;
use EnrolmentSync\Database\Schema;
use EnrolmentSync\Import\ImportService;
use EnrolmentSync\Import\Origin;
use EnrolmentSync\Import\PreviewTokens;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Base for tests against PostgreSQL. Connection settings come from the environment (DB_HOST,
 * DB_USER, ...) but the database is always TEST_DB_NAME. Every test starts without tables
 * and drops them again afterwards.
 */
abstract class IntegrationTestCase extends TestCase
{
    use TemporaryFiles;

    protected const string NOW = '2026-12-14T00:00:00Z';
    private const string TABLES = 'enrolments, people, import_runs, sync_state';

    protected FrozenClock $clock;
    private ?PDO $pdo = null;

    protected function setUp(): void
    {
        $this->clock = new FrozenClock(new DateTimeImmutable(self::NOW));
        $this->dropTables();
    }

    protected function tearDown(): void
    {
        $this->dropTables();
        $this->pdo = null;
    }

    /**
     * @param array<string, string> $overrides
     * @return array<string, string> the process environment pointed at the test database
     */
    protected static function environment(array $overrides = []): array
    {
        $env = getenv();
        $env['DB_NAME'] = $env['TEST_DB_NAME'] ?? 'sync_test';

        return array_merge($env, $overrides);
    }

    protected static function config(): Config
    {
        return Config::fromEnvironment(self::environment());
    }

    protected function pdo(): PDO
    {
        return $this->pdo ??= (new Database(self::config()->database))->pdo();
    }

    protected function service(int $lockTimeoutSeconds = 0): ImportService
    {
        $config = self::config();

        return new ImportService(
            new Database($config->database),
            new Schema(),
            new PreviewTokens('test-secret', 1800, $this->clock),
            $this->clock,
            $lockTimeoutSeconds,
        );
    }

    /** Applies CSV text through the service (origin cli, no token) and returns what was streamed. */
    protected function apply(string $csv): CollectingSink
    {
        $sink = new CollectingSink();
        $this->service()->apply($this->temporaryFile($csv), 'test.csv', Origin::Cli, null, $sink, $sink);

        return $sink;
    }

    protected function preview(string $csv): CollectingSink
    {
        $sink = new CollectingSink();
        $this->service()->preview($this->temporaryFile($csv), 'test.csv', Origin::Cli, $sink, $sink);

        return $sink;
    }

    protected function createSchema(): void
    {
        (new Schema())->create($this->pdo());
    }

    protected function dropTables(): void
    {
        $this->pdo()->exec('DROP TABLE IF EXISTS ' . self::TABLES . ' CASCADE');
    }

    /**
     * @return list<string> names of the application's tables that exist
     */
    protected function existingTables(): array
    {
        $statement = $this->pdo()->query(
            "SELECT tablename FROM pg_tables WHERE schemaname = 'public'"
            . " AND tablename IN ('people', 'enrolments', 'import_runs', 'sync_state') ORDER BY tablename",
        );
        self::assertNotFalse($statement);

        return array_values(array_filter($statement->fetchAll(PDO::FETCH_COLUMN), is_string(...)));
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function rows(string $sql): array
    {
        $statement = $this->pdo()->query($sql);
        self::assertNotFalse($statement);

        /** @var list<array<string, mixed>> */
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    protected function scalar(string $sql): mixed
    {
        $statement = $this->pdo()->query($sql);
        self::assertNotFalse($statement);

        return $statement->fetchColumn();
    }

    protected function intScalar(string $sql): int
    {
        $value = $this->scalar($sql);
        self::assertIsInt($value, $sql);

        return $value;
    }

    /**
     * Stored data without ids and bookkeeping, to compare outcomes.
     *
     * @return list<array<string, mixed>>
     */
    protected function storedData(): array
    {
        return $this->rows(<<<'SQL'
            SELECT p.email, p.first_name, p.last_name, p.source_updated_at AS person_updated,
                   e.course_code, e.role, e.status, e.starts_at, e.ends_at, e.source_updated_at
            FROM people p LEFT JOIN enrolments e ON e.person_id = p.id
            ORDER BY p.email, e.course_code
            SQL);
    }

    /**
     * Stored rows with their physical row versions (xmin) and updated_at, to prove nothing was written.
     *
     * @return list<array<string, mixed>>
     */
    protected function rowVersions(): array
    {
        return [
            ...$this->rows('SELECT id, xmin::text AS xmin, updated_at FROM people ORDER BY id'),
            ...$this->rows('SELECT id, xmin::text AS xmin, updated_at FROM enrolments ORDER BY id'),
        ];
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $env
     */
    protected static function runCli(array $arguments, array $env = []): CliResult
    {
        return self::startCli($arguments, $env)->wait();
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $env
     * @param list<string> $phpOptions e.g. ['-d', 'memory_limit=128M']
     */
    protected static function startCli(array $arguments, array $env = [], array $phpOptions = []): CliProcess
    {
        return new CliProcess(
            [PHP_BINARY, ...$phpOptions, dirname(__DIR__, 2) . '/bin/sync', ...$arguments],
            self::environment($env),
        );
    }
}
