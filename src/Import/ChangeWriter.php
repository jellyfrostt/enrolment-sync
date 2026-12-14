<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Domain\Action;
use EnrolmentSync\Domain\Timestamp;
use EnrolmentSync\Validation\ValidRow;
use LogicException;
use PDO;

/**
 * Writes one apply's changes, chunk by chunk, inside the apply transaction.
 *
 * Every upsert is also guarded in SQL: it only overwrites a stored row whose
 * source_updated_at is not newer and whose values actually differ, so even a stale plan
 * could neither go back in time nor touch updated_at of an identical row.
 *
 * People: names come only from a person's name-source row. A new enrolment can come before
 * that row in the file, and its person must already exist (foreign key), so it inserts a
 * placeholder person (source_updated_at = -infinity, ON CONFLICT DO NOTHING). The name-source
 * row always overwrites it later in the same transaction; assertNoPlaceholdersLeft() checks that.
 */
final class ChangeWriter
{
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

    private const string INSERT_PLACEHOLDER_PEOPLE = <<<'SQL'
        INSERT INTO people (email, first_name, last_name, source_updated_at)
        VALUES %s
        ON CONFLICT (email) DO NOTHING
        SQL;

    private const string UPSERT_ENROLMENTS = <<<'SQL'
        INSERT INTO enrolments (person_id, course_code, role, starts_at, ends_at, status, source_updated_at)
        SELECT p.id, v.course_code, v.role, v.starts_at::timestamptz, v.ends_at::timestamptz,
               v.status, v.source_updated_at::timestamptz
        FROM (VALUES %s) AS v (email, course_code, role, starts_at, ends_at, status, source_updated_at)
        JOIN people p ON p.email = v.email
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

    private int $changedRows = 0;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param list<array{ValidRow, Decision}> $decisions one chunk of in-file winners
     */
    public function write(array $decisions): void
    {
        $people = [];
        $placeholders = [];
        $enrolments = [];
        foreach ($decisions as [$row, $decision]) {
            if ($decision->writesPerson) {
                $people[] = [$row->email, $row->firstName, $row->lastName, Timestamp::toSql($row->sourceUpdatedAt)];
            } elseif ($decision->action === Action::Create) {
                $placeholders[$row->email] = [
                    $row->email,
                    $row->firstName,
                    $row->lastName,
                    PostgresStoredState::PLACEHOLDER_TIMESTAMP,
                ];
            }
            if ($decision->writesEnrolment) {
                $enrolments[] = [
                    $row->email,
                    $row->courseCode,
                    $row->role,
                    Timestamp::toSql($row->startsAt),
                    Timestamp::toSql($row->endsAt),
                    $row->status,
                    Timestamp::toSql($row->sourceUpdatedAt),
                ];
            }
        }

        $this->execute(self::UPSERT_PEOPLE, $people);
        $this->execute(self::INSERT_PLACEHOLDER_PEOPLE, array_values($placeholders));
        $this->execute(self::UPSERT_ENROLMENTS, $enrolments);
    }

    /**
     * @param list<array{string, string}> $keys (email, course_code)
     */
    public function deleteEnrolments(array $keys): void
    {
        $this->execute(self::DELETE_ENROLMENTS, $keys);
    }

    /** Rows inserted, updated or deleted so far (placeholders included). */
    public function changedRows(): int
    {
        return $this->changedRows;
    }

    /**
     * Every placeholder person must have been overwritten by its name-source row. If one is
     * left the plan was inconsistent; throwing rolls the whole import back.
     */
    public function assertNoPlaceholdersLeft(): void
    {
        $statement = $this->pdo->prepare('SELECT email FROM people WHERE source_updated_at = ?::timestamptz LIMIT 1');
        $statement->execute([PostgresStoredState::PLACEHOLDER_TIMESTAMP]);
        $email = $statement->fetchColumn();
        if ($email !== false) {
            throw new LogicException(sprintf('Import plan error: person %s has no names.', (string) $email));
        }
    }

    /**
     * @param list<list<string>> $rows rows of equal length, used as one multi-row VALUES list
     */
    private function execute(string $sqlTemplate, array $rows): void
    {
        if ($rows === []) {
            return;
        }
        $tuple = '(' . implode(', ', array_fill(0, count($rows[0]), '?')) . ')';
        $statement = $this->pdo->prepare(sprintf($sqlTemplate, implode(', ', array_fill(0, count($rows), $tuple))));
        $statement->execute(array_merge(...$rows));
        $this->changedRows += $statement->rowCount();
    }
}
