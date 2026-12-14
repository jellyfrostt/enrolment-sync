<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Tests\Support\IntegrationTestCase;

/**
 * What reviewers run: the CLI dry run of the sample against an empty database (no schema).
 */
final class SampleGoldenTest extends IntegrationTestCase
{
    private const string SAMPLE = __DIR__ . '/../../sample/enrolments_sample.csv';

    public function testDryRunOfTheSamplePrintsExactlyTheExpectedJson(): void
    {
        $expectedRows = [];
        for ($line = 1; $line <= 36; $line++) {
            [$action, $reason] = match ($line) {
                5 => ['skip', 'invalid_email'],          // john@example.com@example.com
                10 => ['skip', 'missing_field'],         // empty last_name
                15, 16 => ['conflict', 'role_conflict_in_file'], // user15 in ENG120 as assistant and teacher
                default => ['create', 'ok'],
            };
            $expectedRows[] = sprintf('{"line":%d,"action":"%s","reason":"%s"}', $line, $action, $reason);
        }

        $result = self::runCli(['import', '--file', self::SAMPLE, '--dry-run', '--format=json']);

        self::assertSame('', $result->stderr);
        self::assertSame(0, $result->exitCode);
        self::assertSame('{"rows":[' . implode(',', $expectedRows) . "]}\n", $result->stdout);
        self::assertSame([], $this->existingTables(), 'a dry run must not create the schema');
    }

    public function testFormatOptionAlsoWorksWithASpace(): void
    {
        $withEquals = self::runCli(['import', '--file', self::SAMPLE, '--dry-run', '--format=json']);
        $withSpace = self::runCli(['import', '--file=' . self::SAMPLE, '--format', 'json', '--dry-run']);

        self::assertSame(0, $withSpace->exitCode);
        self::assertSame($withEquals->stdout, $withSpace->stdout);
    }

    public function testFormatValueIsCaseInsensitive(): void
    {
        $json = self::runCli(['import', '--file', self::SAMPLE, '--dry-run', '--format=json']);
        $upper = self::runCli(['import', '--file', self::SAMPLE, '--dry-run', '--format=JSON']);
        $text = self::runCli(['import', '--file', self::SAMPLE, '--dry-run', '--format', ' Text ']);

        self::assertSame(0, $upper->exitCode, $upper->stderr);
        self::assertSame($json->stdout, $upper->stdout);
        self::assertSame(0, $text->exitCode, $text->stderr);
        self::assertStringStartsWith('Dry run (nothing was written) of ', $text->stdout);
    }

    public function testApplyStoresNormalisedValuesInUtc(): void
    {
        $result = self::runCli(['import', '--file', self::SAMPLE, '--format=json']);

        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertSame(32, $this->intScalar('SELECT count(*) FROM enrolments'));
        self::assertSame(32, $this->intScalar('SELECT count(*) FROM people'));
        self::assertSame([[
            'email' => 'user1@example.com',
            'first_name' => 'Linh',
            'last_name' => 'Nakamura',
            'course_code' => 'PHY210',
            'role' => 'student',
            'status' => 'active',
            'starts_at' => '2026-03-10T20:00:00+00:00',
            'ends_at' => '2026-11-11T04:00:00+00:00',
            'source_updated_at' => '2026-02-10T19:00:00+00:00',
        ]], $this->rows(<<<'SQL'
            SELECT p.email, p.first_name, p.last_name, e.course_code, e.role, e.status,
                   to_char(e.starts_at, 'YYYY-MM-DD"T"HH24:MI:SSOF:"00"') AS starts_at,
                   to_char(e.ends_at, 'YYYY-MM-DD"T"HH24:MI:SSOF:"00"') AS ends_at,
                   to_char(e.source_updated_at, 'YYYY-MM-DD"T"HH24:MI:SSOF:"00"') AS source_updated_at
            FROM enrolments e JOIN people p ON p.id = e.person_id WHERE p.email = 'user1@example.com'
            SQL));
        self::assertSame(0, $this->intScalar("SELECT count(*) FROM people WHERE email LIKE 'user15%'"));
    }
}
