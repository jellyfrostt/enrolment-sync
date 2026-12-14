<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Csv\CsvFile;
use EnrolmentSync\Validation\Rejection;
use EnrolmentSync\Validation\RowValidator;

/**
 * Pass 1 of the planner: what the whole file says, kept as compact scalars so a
 * 200,000-row file fits in 128 MB (ARCHITECTURE §5). No per-row objects are stored.
 *
 * Per enrolment key one int packs the first valid row's line and its role. Without a role
 * conflict every valid row of a key has the same role, so the first one is the in-file winner
 * (rule 3) and later ones are duplicates or stale. Keys whose valid rows carry more than one
 * role (rare) are also listed with each role's first line, for the conflict messages.
 *
 * Keys are fixed-size binary hashes, not the emails and course codes themselves (up to a few
 * hundred bytes each), so memory does not grow with their length. A person key is the 16-byte
 * xxh128 of the email; an enrolment key is the person key followed by the 8-byte xxh64 of the
 * course code, so it still tells which person it belongs to. Collisions are negligible: two
 * different emails share a key with probability about n^2 / 2^129 (around 10^-29 for 200,000
 * emails), and two courses of the same person about k^2 / 2^65 for k courses.
 */
final class InFileIndex
{
    private const array ROLE_CODES = ['student' => 0, 'teacher' => 1, 'assistant' => 2];
    private const int PERSON_KEY_BYTES = 16;

    /** @var array<string, int> enrolment key => first valid row's line << 2 | its role code */
    private array $enrolments = [];

    /** @var array<string, array<string, int>> enrolment key => role => first line, only for role conflicts */
    private array $roleConflicts = [];

    /** @var list<int> source_updated_at (UTC microseconds) per data line, index = line - 1; 0 if invalid */
    private array $sourceUpdatedAt = [];

    /** @var array<string, int> person key => line of the row whose names are written (§4.1) */
    private array $nameSourceLines = [];

    /** @var array<string, true> keys of rows that failed validation; they still protect from removal */
    private array $invalidRowKeys = [];

    public static function build(CsvFile $file, RowValidator $validator): self
    {
        $index = new self();
        foreach ($file->records() as $record) {
            $row = $validator->validate($record, $file->columns);
            if ($row instanceof Rejection) {
                $index->sourceUpdatedAt[] = 0;
                if ($row->email !== null && $row->courseCode !== null) {
                    $index->invalidRowKeys[self::key($row->email, $row->courseCode)] = true;
                }
                continue;
            }

            $index->sourceUpdatedAt[] = $row->sourceUpdatedAt;
            $key = self::key($row->email, $row->courseCode);
            $first = $index->enrolments[$key] ?? null;
            if ($first === null) {
                $index->enrolments[$key] = $record->line << 2 | self::ROLE_CODES[$row->role];
            } elseif (($first & 3) !== self::ROLE_CODES[$row->role]) {
                $index->roleConflicts[$key] ??= [self::roleName($first & 3) => $first >> 2];
                $index->roleConflicts[$key][$row->role] ??= $record->line;
            }
        }
        $index->chooseNameSources();

        return $index;
    }

    /** Enrolment key: the person key followed by the course code's hash. */
    public static function key(string $email, string $courseCode): string
    {
        return self::personKey($email) . hash('xxh64', $courseCode, true);
    }

    private static function personKey(string $email): string
    {
        return hash('xxh128', $email, true);
    }

    public function totalRows(): int
    {
        return count($this->sourceUpdatedAt);
    }

    /**
     * Rows that reach rule 4 (valid, not in a role conflict, first of their email and course):
     * the rows an apply would create, update, keep, or skip as older than the database.
     */
    public function winners(): int
    {
        return count($this->enrolments) - count($this->roleConflicts);
    }

    /**
     * Rule 2: the roles of this email and course, each with the line where it first appears,
     * in line order; empty when all its valid rows have the same role.
     *
     * @return array<string, int> role => line
     */
    public function conflictingRoles(string $email, string $courseCode): array
    {
        return $this->roleConflicts[self::key($email, $courseCode)] ?? [];
    }

    /** Line of the first valid row for this email and course. */
    public function firstLine(string $email, string $courseCode): int
    {
        return $this->enrolments[self::key($email, $courseCode)] >> 2;
    }

    public function sourceUpdatedAtOfLine(int $line): int
    {
        return $this->sourceUpdatedAt[$line - 1];
    }

    public function isNameSource(string $email, int $line): bool
    {
        return ($this->nameSourceLines[self::personKey($email)] ?? 0) === $line;
    }

    /** Removal protection: does any row of the file, valid or not, name this enrolment? */
    public function mentions(string $email, string $courseCode): bool
    {
        $key = self::key($email, $courseCode);

        return isset($this->enrolments[$key]) || isset($this->invalidRowKeys[$key]);
    }

    private static function roleName(int $roleCode): string
    {
        return (string) array_search($roleCode, self::ROLE_CODES, true);
    }

    /**
     * §4.1: per email, the in-file winner (not in conflict) with the greatest source_updated_at;
     * ties go to the earliest line. Keys were inserted in winner-line order, so a strict ">"
     * keeps the earliest line on ties.
     */
    private function chooseNameSources(): void
    {
        foreach ($this->enrolments as $key => $packed) {
            if (isset($this->roleConflicts[$key])) {
                continue;
            }
            $person = substr((string) $key, 0, self::PERSON_KEY_BYTES);
            $line = $packed >> 2;
            $current = $this->nameSourceLines[$person] ?? null;
            if ($current === null || $this->sourceUpdatedAtOfLine($line) > $this->sourceUpdatedAtOfLine($current)) {
                $this->nameSourceLines[$person] = $line;
            }
        }
    }
}
