<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use PDO;
use PDOStatement;
use UnexpectedValueException;

/**
 * StoredState read from PostgreSQL inside the caller's transaction.
 * Timestamps are fetched as integer microseconds so no time zone parsing happens in PHP.
 */
final class PostgresStoredState implements StoredState
{
    private const int FETCH_SIZE = 1000;

    /** Placeholder people get this watermark until their name-source row overwrites them (see ChangeWriter). */
    public const string PLACEHOLDER_TIMESTAMP = '-infinity';

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function revision(): int
    {
        return (int) $this->query('SELECT revision FROM sync_state WHERE id = 1')->fetchColumn();
    }

    public function enrolments(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $statement = $this->pdo->prepare(sprintf(
            <<<'SQL'
            SELECT p.email, e.course_code, e.role, e.status,
                   (EXTRACT(EPOCH FROM e.starts_at) * 1000000)::bigint AS starts_at,
                   (EXTRACT(EPOCH FROM e.ends_at) * 1000000)::bigint AS ends_at,
                   (EXTRACT(EPOCH FROM e.source_updated_at) * 1000000)::bigint AS source_updated_at
            FROM (VALUES %s) AS k (email, course_code)
            JOIN people p ON p.email = k.email
            JOIN enrolments e ON e.person_id = p.id AND e.course_code = k.course_code
            SQL,
            implode(', ', array_fill(0, count($keys), '(?::text, ?::text)')),
        ));
        $statement->execute(array_merge(...$keys));

        $found = [];
        foreach (self::rows($statement) as $row) {
            $found[InFileIndex::key(self::text($row, 'email'), self::text($row, 'course_code'))] = new StoredEnrolment(
                self::text($row, 'role'),
                self::integer($row, 'starts_at'),
                self::integer($row, 'ends_at'),
                self::text($row, 'status'),
                self::integer($row, 'source_updated_at'),
            );
        }

        return $found;
    }

    public function people(array $emails): array
    {
        if ($emails === []) {
            return [];
        }
        $statement = $this->pdo->prepare(sprintf(
            <<<'SQL'
            SELECT email, first_name, last_name,
                   (EXTRACT(EPOCH FROM source_updated_at) * 1000000)::bigint AS source_updated_at
            FROM people
            WHERE email IN (%s) AND source_updated_at <> '%s'
            SQL,
            implode(', ', array_fill(0, count($emails), '?')),
            self::PLACEHOLDER_TIMESTAMP,
        ));
        $statement->execute($emails);

        $found = [];
        foreach (self::rows($statement) as $row) {
            $found[self::text($row, 'email')] = new StoredPerson(
                self::text($row, 'first_name'),
                self::text($row, 'last_name'),
                self::integer($row, 'source_updated_at'),
            );
        }

        return $found;
    }

    public function allEnrolmentKeys(): iterable
    {
        $this->pdo->exec(<<<'SQL'
            DECLARE stored_enrolment_keys NO SCROLL CURSOR FOR
            SELECT p.email, e.course_code, e.role
            FROM enrolments e JOIN people p ON p.id = e.person_id
            ORDER BY p.email, e.course_code
            SQL);
        do {
            $rows = self::rows($this->query(sprintf('FETCH %d FROM stored_enrolment_keys', self::FETCH_SIZE)));
            foreach ($rows as $row) {
                yield new Removal(self::text($row, 'email'), self::text($row, 'course_code'), self::text($row, 'role'));
            }
        } while (count($rows) === self::FETCH_SIZE);
        // Not in a finally block: after an error the rollback closes the cursor anyway.
        $this->pdo->exec('CLOSE stored_enrolment_keys');
    }

    private function query(string $sql): PDOStatement
    {
        $statement = $this->pdo->query($sql);
        assert($statement instanceof PDOStatement);

        return $statement;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function rows(PDOStatement $statement): array
    {
        /** @var list<array<string, mixed>> */
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function text(array $row, string $column): string
    {
        $value = $row[$column] ?? null;
        if (!is_string($value)) {
            throw new UnexpectedValueException(sprintf('Column %s is not text.', $column));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function integer(array $row, string $column): int
    {
        $value = $row[$column] ?? null;
        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }
        if (!is_int($value)) {
            throw new UnexpectedValueException(sprintf('Column %s is not an integer.', $column));
        }

        return $value;
    }
}
