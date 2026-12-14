<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use PDO;

/**
 * Writes the planned changes of one apply inside the apply transaction, in three phases:
 * people, then deletions, then enrolments (every enrolment's person exists by then).
 *
 * Every upsert is also guarded in SQL: it only overwrites a stored row whose
 * source_updated_at is not newer and whose values actually differ, so even a stale plan
 * could neither go back in time nor touch updated_at of an identical row.
 *
 * Statistics: autovacuum cannot analyse rows that are not committed yet, so after this transaction
 * writes many rows into a nearly empty table, PostgreSQL still plans as if the table were empty.
 * - The foreign-key check of each new enrolment (SELECT ... FROM people WHERE id = $1) is planned
 *   once per connection and cached. Planned against a tiny people table it is a sequential scan,
 *   and every later check scans all people again. ANALYZE people after writing them makes
 *   PostgreSQL plan it again, now with an index scan (this matters for the long-lived MCP
 *   connection, whose cached plan may come from an earlier import).
 * - ANALYZE enrolments at the end gives the next preview or import correct statistics at once,
 *   instead of whenever autovacuum gets to it. Planned with "enrolments is empty", the per-chunk
 *   lookup joins on course_code first, which multiplies rows when few courses are shared by many
 *   people, and a 200,000-row dry run took minutes instead of seconds.
 */
final class ChangeWriter
{
    /** Rows per INSERT or DELETE statement. */
    public const int BATCH_SIZE = 500;

    private const string UPSERT_PEOPLE = <<<'SQL'
        INSERT INTO people (email, first_name, last_name, source_updated_at)
        VALUES %s
        ON CONFLICT (email) DO UPDATE SET
            first_name = EXCLUDED.first_name,
            last_name = EXCLUDED.last_name,
            source_updated_at = EXCLUDED.source_updated_at,
            updated_at = now()
        WHERE people.source_updated_at <= EXCLUDED.source_updated_at
          AND (people.first_name, people.last_name, people.source_updated_at)
              IS DISTINCT FROM (EXCLUDED.first_name, EXCLUDED.last_name, EXCLUDED.source_updated_at)
        SQL;

    // A person missing here would be a planning error: the subquery then gives NULL and the
    // NOT NULL constraint fails the import, instead of the row being dropped silently.
    private const string UPSERT_ENROLMENTS = <<<'SQL'
        INSERT INTO enrolments (person_id, course_code, role, starts_at, ends_at, status, source_updated_at)
        SELECT (SELECT p.id FROM people p WHERE p.email = v.email), v.course_code, v.role,
               v.starts_at::timestamptz, v.ends_at::timestamptz, v.status, v.source_updated_at::timestamptz
        FROM (VALUES %s) AS v (email, course_code, role, starts_at, ends_at, status, source_updated_at)
        ON CONFLICT (person_id, course_code) DO UPDATE SET
            role = EXCLUDED.role,
            starts_at = EXCLUDED.starts_at,
            ends_at = EXCLUDED.ends_at,
            status = EXCLUDED.status,
            source_updated_at = EXCLUDED.source_updated_at,
            updated_at = now()
        WHERE enrolments.source_updated_at <= EXCLUDED.source_updated_at
          AND (enrolments.role, enrolments.starts_at, enrolments.ends_at, enrolments.status,
               enrolments.source_updated_at)
              IS DISTINCT FROM (EXCLUDED.role, EXCLUDED.starts_at, EXCLUDED.ends_at, EXCLUDED.status,
               EXCLUDED.source_updated_at)
        SQL;

    private const string DELETE_ENROLMENTS = <<<'SQL'
        DELETE FROM enrolments e
        USING people p, (VALUES %s) AS v (email, course_code)
        WHERE e.person_id = p.id AND p.email = v.email AND e.course_code = v.course_code
        SQL;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @return int rows inserted, updated or deleted
     */
    public function write(PlannedWrites $writes): int
    {
        $people = $this->executeAll(self::UPSERT_PEOPLE, $writes->people(self::BATCH_SIZE));
        $this->analyzeIfChanged('people', $people);
        $removed = $this->executeAll(self::DELETE_ENROLMENTS, $writes->removals(self::BATCH_SIZE));
        $enrolments = $this->executeAll(self::UPSERT_ENROLMENTS, $writes->enrolments(self::BATCH_SIZE));
        $this->analyzeIfChanged('enrolments', $removed + $enrolments);

        return $people + $removed + $enrolments;
    }

    /**
     * @param iterable<list<list<string>>> $batches
     * @return int rows changed
     */
    private function executeAll(string $sqlTemplate, iterable $batches): int
    {
        $changed = 0;
        foreach ($batches as $rows) {
            $tuple = '(' . implode(', ', array_fill(0, count($rows[0]), '?')) . ')';
            $statement = $this->pdo->prepare(sprintf($sqlTemplate, implode(', ', array_fill(0, count($rows), $tuple))));
            $statement->execute(array_merge(...$rows));
            $changed += $statement->rowCount();
        }

        return $changed;
    }

    private function analyzeIfChanged(string $table, int $changedRows): void
    {
        if ($changedRows > 0) {
            $this->pdo->exec('ANALYZE ' . $table);
        }
    }
}
