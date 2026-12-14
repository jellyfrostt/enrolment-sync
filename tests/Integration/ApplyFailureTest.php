<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Tests\Support\CsvBuilder;
use EnrolmentSync\Tests\Support\IntegrationTestCase;

/**
 * An apply that fails part-way, after rows were already classified and streamed to the
 * report, changes nothing and reports nothing but the error (ARCHITECTURE §6, §8).
 */
final class ApplyFailureTest extends IntegrationTestCase
{
    public function testDatabaseErrorInALaterBatchRollsEverythingBackAndPrintsNoReport(): void
    {
        $this->apply(CsvBuilder::csv([['email' => 'kept@example.com']]));
        // Stands in for any database error: the 1,200th enrolment cannot be written.
        $this->pdo()->exec(<<<'SQL'
            CREATE OR REPLACE FUNCTION fail_on_boom() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'injected failure';
            END $$
            SQL);
        $this->pdo()->exec(<<<'SQL'
            CREATE TRIGGER fail_on_boom BEFORE INSERT ON enrolments
            FOR EACH ROW WHEN (NEW.course_code = 'BOOM') EXECUTE FUNCTION fail_on_boom()
            SQL);
        $before = $this->storedData();
        $rows = [];
        for ($i = 1; $i <= 1500; $i++) {
            $rows[] = ['email' => "p$i@example.com", 'course_code' => $i === 1200 ? 'BOOM' : 'CS101'];
        }

        $result = self::runCli(['import', '--file', $this->temporaryFile(CsvBuilder::csv($rows)), '--format=json']);

        self::assertSame(4, $result->exitCode, $result->stderr);
        self::assertSame('', $result->stdout, 'no half report on stdout');
        self::assertStringContainsString('injected failure', $result->stderr);
        self::assertSame($before, $this->storedData(), 'people written in earlier batches were rolled back too');
        self::assertSame(1, $this->intScalar('SELECT count(*) FROM import_runs'));
        self::assertSame(1, $this->intScalar('SELECT revision FROM sync_state'));
    }
}
