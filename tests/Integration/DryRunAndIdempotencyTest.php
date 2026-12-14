<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Tests\Support\IntegrationTestCase;

final class DryRunAndIdempotencyTest extends IntegrationTestCase
{
    private const string SAMPLE = __DIR__ . '/../../sample/enrolments_sample.csv';

    public function testDryRunChangesNothingInAPopulatedDatabase(): void
    {
        self::assertSame(0, self::runCli(['import', '--file', self::SAMPLE])->exitCode);
        $file = $this->temporaryFile(str_replace(
            ['user1@example.com,Linh', 'ENG120,teacher,2026-03-03'],
            ['user1@example.com,LINH', 'ENG120,student,2026-03-03'],
            (string) file_get_contents(self::SAMPLE),
        ));
        $versionsBefore = $this->rowVersions();
        $dataBefore = $this->storedData();
        $runsBefore = $this->scalar('SELECT count(*) FROM import_runs');
        $revisionBefore = $this->scalar('SELECT revision FROM sync_state');

        $result = self::runCli(['import', '--file', $file, '--dry-run', '--format=json']);

        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertStringContainsString('"action":"update"', $result->stdout);
        self::assertSame($versionsBefore, $this->rowVersions());
        self::assertSame($dataBefore, $this->storedData());
        self::assertSame($runsBefore, $this->scalar('SELECT count(*) FROM import_runs'));
        self::assertSame($revisionBefore, $this->scalar('SELECT revision FROM sync_state'));
    }

    public function testApplyingTheSameFileTwiceChangesNothingTheSecondTime(): void
    {
        $first = self::runCli(['import', '--file', self::SAMPLE, '--format=json']);
        self::assertSame(0, $first->exitCode, $first->stderr);
        $versions = $this->rowVersions();
        $revision = $this->scalar('SELECT revision FROM sync_state');

        $second = self::runCli(['import', '--file', self::SAMPLE, '--format=json']);

        self::assertSame(0, $second->exitCode, $second->stderr);
        self::assertSame(
            str_replace('"action":"create"', '"action":"unchanged"', $first->stdout),
            $second->stdout,
            'every row that was created is now unchanged; skips and conflicts stay the same',
        );
        self::assertSame($versions, $this->rowVersions(), 'no row was rewritten (xmin and updated_at kept)');
        self::assertSame($revision, $this->scalar('SELECT revision FROM sync_state'));
        self::assertSame(2, $this->intScalar('SELECT count(*) FROM import_runs'));
    }

    public function testAuditRowRecordsTheRun(): void
    {
        self::assertSame(0, self::runCli(['import', '--file', self::SAMPLE])->exitCode);

        $run = $this->rows(
            'SELECT origin, file_name, file_sha256, counts, removed FROM import_runs',
        )[0];

        self::assertSame('cli', $run['origin']);
        self::assertSame(self::SAMPLE, $run['file_name']);
        self::assertSame(hash_file('sha256', self::SAMPLE), $run['file_sha256']);
        self::assertSame(0, $run['removed']);
        self::assertIsString($run['counts']);
        $counts = json_decode($run['counts'], true);
        self::assertIsArray($counts);
        self::assertEquals(
            ['create' => 32, 'update' => 0, 'unchanged' => 0, 'skip' => 2, 'conflict' => 2],
            $counts['actions'],
        );
        self::assertSame(1, $this->intScalar('SELECT revision FROM sync_state'));
        self::assertSame(
            ['id', 'started_at', 'finished_at', 'origin', 'file_name', 'file_sha256', 'counts', 'removed'],
            array_column($this->rows(
                "SELECT column_name FROM information_schema.columns WHERE table_name = 'import_runs'"
                . ' ORDER BY ordinal_position',
            ), 'column_name'),
            'only columns that are written',
        );
    }
}
