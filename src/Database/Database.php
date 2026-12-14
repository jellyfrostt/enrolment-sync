<?php

declare(strict_types=1);

namespace EnrolmentSync\Database;

use EnrolmentSync\Config\DatabaseConfig;
use EnrolmentSync\Exception\DatabaseException;
use PDO;
use PDOException;
use Throwable;

/**
 * Lazily opened PostgreSQL connection plus the two transaction shapes the import uses.
 *
 * The connection is only opened when first needed, so file errors are reported before
 * (and without) touching the database. PDO errors become DatabaseException.
 */
final class Database
{
    private ?PDO $pdo = null;

    public function __construct(private readonly DatabaseConfig $config)
    {
    }

    public function pdo(): PDO
    {
        if ($this->pdo === null) {
            try {
                $pdo = new PDO($this->config->dsn(), $this->config->user, $this->config->password, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                ]);
                // All timestamps are converted in PHP; the session must never apply a local zone.
                $pdo->exec("SET TIME ZONE 'UTC'");
            } catch (PDOException $e) {
                throw new DatabaseException('Cannot connect to the database: ' . self::firstLine($e), 0, $e);
            }
            $this->pdo = $pdo;
        }

        return $this->pdo;
    }

    /**
     * Runs $work in a read-only transaction with one snapshot for every query, then rolls back.
     *
     * @template T
     * @param callable(PDO): T $work
     * @return T
     */
    public function readOnly(callable $work): mixed
    {
        return $this->run('START TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY', $work, commit: false);
    }

    /**
     * Runs $work in one read-write transaction; any exception rolls everything back.
     *
     * @template T
     * @param callable(PDO): T $work
     * @return T
     */
    public function transaction(callable $work): mixed
    {
        return $this->run('START TRANSACTION', $work, commit: true);
    }

    /**
     * @template T
     * @param callable(PDO): T $work
     * @return T
     */
    private function run(string $begin, callable $work, bool $commit): mixed
    {
        $pdo = $this->pdo();
        try {
            $pdo->exec($begin);
            $result = $work($pdo);
            $pdo->exec($commit ? 'COMMIT' : 'ROLLBACK');

            return $result;
        } catch (Throwable $e) {
            self::rollBackQuietly($pdo);
            if ($e instanceof PDOException) {
                throw new DatabaseException('Database error: ' . self::firstLine($e), 0, $e);
            }
            throw $e;
        }
    }

    private static function rollBackQuietly(PDO $pdo): void
    {
        try {
            $pdo->exec('ROLLBACK');
        } catch (PDOException) {
            // The connection may be gone; the server rolls back an abandoned transaction itself.
        }
    }

    private static function firstLine(PDOException $e): string
    {
        return trim(strtok($e->getMessage(), "\n") ?: $e->getMessage());
    }
}
