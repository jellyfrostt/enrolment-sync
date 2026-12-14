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
 * Per enrolment key one int packs the first valid row's line, its role and a role-conflict bit.
 * Without a conflict every valid row of a key has the same role, so the first one is the
 * in-file winner (rule 3) and later ones are duplicates or stale.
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
    private const int CONFLICT_BIT = 1;
    private const int PERSON_KEY_BYTES = 16;

    /** @var array<string, int> enrolment key => winner line << 3 | role code << 1 | conflict bit */
    private array $enrolments = [];

    /** @var list<int> source_updated_at (UTC microseconds) per data line, index = line - 1; 0 if invalid */
    private array $sourceUpdatedAt = [];

    /** @var array<string, int> person key => line of the row whose names are written (§4.1) */
    private array $nameSourceLines = [];

    /** @var array<string, true> keys of rows that failed validation; they still protect from removal */
    private array $invalidRowKeys = [];

    private int $validRows = 0;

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

            $index->validRows++;
            $index->sourceUpdatedAt[] = $row->sourceUpdatedAt;
            $key = self::key($row->email, $row->courseCode);
            $roleCode = self::ROLE_CODES[$row->role];
            if (!isset($index->enrolments[$key])) {
                $index->enrolments[$key] = $record->line << 3 | $roleCode << 1;
            } elseif (($index->enrolments[$key] >> 1 & 3) !== $roleCode) {
                $index->enrolments[$key] |= self::CONFLICT_BIT;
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

    public function validRows(): int
    {
        return $this->validRows;
    }

    /** Rule 2: valid rows of this email and course carry more than one role. */
    public function hasRoleConflict(string $email, string $courseCode): bool
    {
        return ($this->packed($email, $courseCode) & self::CONFLICT_BIT) === self::CONFLICT_BIT;
    }

    /** Line of the first valid row for this email and course. */
    public function firstLine(string $email, string $courseCode): int
    {
        return $this->packed($email, $courseCode) >> 3;
    }

    /** Role of the first valid row for this email and course. */
    public function firstRole(string $email, string $courseCode): string
    {
        return (string) array_search($this->packed($email, $courseCode) >> 1 & 3, self::ROLE_CODES, true);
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

    private function packed(string $email, string $courseCode): int
    {
        return $this->enrolments[self::key($email, $courseCode)];
    }

    /**
     * §4.1: per email, the in-file winner (not in conflict) with the greatest source_updated_at;
     * ties go to the earliest line. Keys were inserted in winner-line order, so a strict ">"
     * keeps the earliest line on ties.
     */
    private function chooseNameSources(): void
    {
        foreach ($this->enrolments as $key => $packed) {
            if (($packed & self::CONFLICT_BIT) === self::CONFLICT_BIT) {
                continue;
            }
            $person = substr((string) $key, 0, self::PERSON_KEY_BYTES);
            $line = $packed >> 3;
            $current = $this->nameSourceLines[$person] ?? null;
            if ($current === null || $this->sourceUpdatedAtOfLine($line) > $this->sourceUpdatedAtOfLine($current)) {
                $this->nameSourceLines[$person] = $line;
            }
        }
    }
}
