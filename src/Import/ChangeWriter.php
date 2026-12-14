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
 * Statistics: autovacuum only analyses committed rows, so right after an import that filled a
 * nearly empty table PostgreSQL would still plan the next preview or import as if the table were
 * empty. The per-chunk lookup then joins enrolments on course_code first, which multiplies rows
 * when many people share a few courses: a 200,000-row dry run straight after such an apply did
 * not finish in 3 minutes (46 s with fresh statistics). So an apply that changed rows ends with
 * ANALYZE, inside its transaction, and commits correct statistics with the data.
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
        $changed = $this->executeAll(self::UPSERT_PEOPLE, $writes->people(self::BATCH_SIZE))
            + $this->executeAll(self::DELETE_ENROLMENTS, $writes->removals(self::BATCH_SIZE))
            + $this->executeAll(self::UPSERT_ENROLMENTS, $writes->enrolments(self::BATCH_SIZE));
        if ($changed > 0) {
            $this->pdo->exec('ANALYZE people, enrolments');
        }

        return $changed;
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
}
