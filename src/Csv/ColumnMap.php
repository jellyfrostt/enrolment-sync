<?php

declare(strict_types=1);

namespace EnrolmentSync\Csv;

use EnrolmentSync\Exception\CsvFormatException;
use EnrolmentSync\Validation\Text;

/**
 * Maps the file's header to the canonical column names (ARCHITECTURE §2.2).
 *
 * Header names are compared case-insensitively with spaces, "_" and "-" removed, so
 * "Email Address", "e-mail" style variants and "COURSE_ID" all resolve. Unknown columns
 * are ignored.
 */
final readonly class ColumnMap
{
    /** canonical name => accepted normalised aliases */
    private const array ALIASES = [
        'email' => ['email', 'emailaddress', 'mail', 'useremail'],
        'first_name' => ['firstname', 'givenname', 'forename'],
        'last_name' => ['lastname', 'surname', 'familyname'],
        'course_code' => ['coursecode', 'course', 'courseid', 'courseshortname', 'shortname'],
        'role' => ['role', 'rolename'],
        'starts_at' => ['startsat', 'start', 'startdate', 'timestart', 'enrolmentstart'],
        'ends_at' => ['endsat', 'end', 'enddate', 'timeend', 'enrolmentend'],
        'status' => ['status', 'enrolmentstatus', 'state'],
        'source_updated_at' => ['sourceupdatedat', 'updatedat', 'lastmodified', 'modifiedat', 'timemodified'],
    ];

    /**
     * @param array<string, int> $indexes canonical column name => position in the record
     * @param list<string> $header the header as written in the file
     */
    private function __construct(
        private array $indexes,
        public array $header,
    ) {
    }

    /**
     * @param list<string> $header
     * @throws CsvFormatException when a required column is missing or two columns mean the same thing
     */
    public static function fromHeader(array $header): self
    {
        $aliasToCanonical = [];
        foreach (self::ALIASES as $canonical => $aliases) {
            foreach ($aliases as $alias) {
                $aliasToCanonical[$alias] = $canonical;
            }
        }

        $indexes = [];
        foreach ($header as $position => $name) {
            $canonical = $aliasToCanonical[self::normaliseName($name)] ?? null;
            if ($canonical === null) {
                continue;
            }
            if (isset($indexes[$canonical])) {
                throw new CsvFormatException(sprintf(
                    'Columns %s and %s both map to %s.',
                    Text::quote($header[$indexes[$canonical]]),
                    Text::quote($name),
                    $canonical,
                ));
            }
            $indexes[$canonical] = $position;
        }

        $missing = array_diff(array_keys(self::ALIASES), array_keys($indexes));
        if ($missing !== []) {
            throw new CsvFormatException(sprintf(
                'Missing required column(s): %s. Found: %s.',
                implode(', ', $missing),
                implode(', ', array_map(Text::quote(...), $header)),
            ));
        }

        return new self($indexes, $header);
    }

    public function headerCount(): int
    {
        return count($this->header);
    }

    /**
     * Fields a record needs to have every required column: the position of the last one, plus 1.
     * Unknown columns after it (e.g. "notes") may be left out, as exporters drop trailing empty fields.
     */
    public function requiredFieldCount(): int
    {
        return max([-1, ...array_values($this->indexes)]) + 1;
    }

    /** The raw value of a canonical column, or null when the record is too short to have it. */
    public function value(CsvRecord $record, string $column): ?string
    {
        return $record->values[$this->indexes[$column]] ?? null;
    }

    private static function normaliseName(string $name): string
    {
        return preg_replace('/[\s\p{Z}_\-]+/u', '', mb_strtolower(Text::trim($name))) ?? $name;
    }
}
