<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Domain\Timestamp;
use EnrolmentSync\Validation\ValidRow;
use JsonException;
use RuntimeException;

/**
 * What an apply decided to write, kept until planning has finished (ImportService plans
 * everything first, then ChangeWriter writes). Each kind of write goes to its own private
 * temporary file, one JSON list per line, so memory stays bounded however large the file is.
 */
final class PlannedWrites
{
    /** @var resource email, first_name, last_name, source_updated_at */
    private $people;

    /** @var resource email, course_code, role, starts_at, ends_at, status, source_updated_at */
    private $enrolments;

    /** @var resource email, course_code */
    private $removals;

    public function __construct()
    {
        $this->people = self::temporaryFile();
        $this->enrolments = self::temporaryFile();
        $this->removals = self::temporaryFile();
    }

    public function add(ValidRow $row, Decision $decision): void
    {
        if ($decision->writesPerson) {
            self::append($this->people, [
                $row->email,
                $row->firstName,
                $row->lastName,
                Timestamp::toSql($row->sourceUpdatedAt),
            ]);
        }
        if ($decision->writesEnrolment) {
            self::append($this->enrolments, [
                $row->email,
                $row->courseCode,
                $row->role,
                Timestamp::toSql($row->startsAt),
                Timestamp::toSql($row->endsAt),
                $row->status,
                Timestamp::toSql($row->sourceUpdatedAt),
            ]);
        }
    }

    public function remove(Removal $removal): void
    {
        self::append($this->removals, [$removal->email, $removal->courseCode]);
    }

    /**
     * @return iterable<list<list<string>>>
     */
    public function people(int $batchSize): iterable
    {
        return self::batches($this->people, $batchSize);
    }

    /**
     * @return iterable<list<list<string>>>
     */
    public function enrolments(int $batchSize): iterable
    {
        return self::batches($this->enrolments, $batchSize);
    }

    /**
     * @return iterable<list<list<string>>>
     */
    public function removals(int $batchSize): iterable
    {
        return self::batches($this->removals, $batchSize);
    }

    /**
     * @return resource
     */
    private static function temporaryFile()
    {
        $file = tmpfile();
        if ($file === false) {
            throw new RuntimeException('Cannot create a temporary file for the planned writes.');
        }

        return $file;
    }

    /**
     * @param resource $file
     * @param list<string> $values
     */
    private static function append($file, array $values): void
    {
        fwrite($file, json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . "\n");
    }

    /**
     * @param resource $file
     * @return iterable<list<list<string>>>
     */
    private static function batches($file, int $batchSize): iterable
    {
        rewind($file);
        $batch = [];
        while (($line = fgets($file)) !== false) {
            $batch[] = self::decode($line);
            if (count($batch) === $batchSize) {
                yield $batch;
                $batch = [];
            }
        }
        if ($batch !== []) {
            yield $batch;
        }
    }

    /**
     * @return list<string>
     * @throws JsonException
     */
    private static function decode(string $line): array
    {
        $values = json_decode($line, true, 2, JSON_THROW_ON_ERROR);
        if (!is_array($values) || !array_is_list($values)) {
            throw new RuntimeException('Corrupt planned writes.');
        }

        return array_map(static fn (mixed $value): string => is_string($value)
            ? $value
            : throw new RuntimeException('Corrupt planned writes.'), $values);
    }
}
