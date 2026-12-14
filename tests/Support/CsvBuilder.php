<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

/**
 * Builds enrolment CSV text from short row specs, with sensible defaults for every column.
 */
final class CsvBuilder
{
    public const string HEADER
        = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';

    private const array DEFAULTS = [
        'email' => 'a@example.com',
        'first_name' => 'Ana',
        'last_name' => 'Smith',
        'course_code' => 'CS101',
        'role' => 'student',
        'starts_at' => '2026-03-01T09:00:00',
        'ends_at' => '2026-11-01T17:00:00',
        'status' => 'active',
        'source_updated_at' => '2026-02-01T08:00:00',
    ];

    /**
     * @param list<array<string, string>> $rows each row overrides some defaults
     */
    public static function csv(array $rows): string
    {
        $lines = [self::HEADER];
        foreach ($rows as $row) {
            $lines[] = implode(',', array_map(
                static fn (string $value): string => str_contains($value, ',') ? '"' . $value . '"' : $value,
                array_values(array_merge(self::DEFAULTS, $row)),
            ));
        }

        return implode("\n", $lines) . "\n";
    }
}
