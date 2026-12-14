<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration\Http;

use EnrolmentSync\Tests\Support\CsvBuilder;

/**
 * The API and the CLI share one core: for the same file and database, the API's preview rows
 * are exactly the CLI dry run's {"rows":[{line, action, reason}]}.
 */
final class CliParityTest extends HttpTestCase
{
    public function testApiRowsEqualTheCliDryRunOnAnEmptyDatabase(): void
    {
        $this->assertParity();
    }

    public function testApiRowsEqualTheCliDryRunAgainstStoredData(): void
    {
        $this->apply(CsvBuilder::csv([
            // newer than the sample's row: stale_source
            ['email' => 'user1@example.com', 'course_code' => 'PHY210', 'source_updated_at' => '2026-03-01T00:00:00'],
            // older and different: update
            ['email' => 'user2@example.com', 'course_code' => 'BIO150', 'role' => 'student'],
            // not in the sample: a removal
            ['email' => 'gone@example.com', 'course_code' => 'ART100'],
        ]));

        $this->assertParity();
    }

    private function assertParity(): void
    {
        $cli = self::runCli(['import', '--file', self::SAMPLE, '--dry-run', '--format=json']);
        self::assertSame(0, $cli->exitCode, $cli->stderr);
        $cliRows = json_decode($cli->stdout, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($cliRows);

        $id = $this->uploadSample()['id'];
        self::assertIsString($id);
        $page = self::json($this->get("/api/imports/$id/rows", ['limit' => '500']));
        self::assertIsArray($page['rows']);
        $apiRows = array_map(
            static fn (mixed $row): array => is_array($row)
                ? ['line' => $row['line'], 'action' => $row['action'], 'reason' => $row['reason']]
                : [],
            $page['rows'],
        );

        self::assertCount(36, $apiRows);
        self::assertSame($cliRows['rows'], $apiRows);
    }
}
