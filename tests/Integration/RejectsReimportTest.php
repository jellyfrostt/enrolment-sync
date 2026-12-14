<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Import\Origin;
use EnrolmentSync\Report\RejectsCsvWriter;
use EnrolmentSync\Tests\Support\CollectingSink;
use EnrolmentSync\Tests\Support\IntegrationTestCase;

/**
 * rejects.csv is meant to be fixed in a spreadsheet and imported again: its extra columns are
 * prefixed with "_", so they never clash with the file's own columns and are ignored as unknown.
 */
final class RejectsReimportTest extends IntegrationTestCase
{
    private const string ROW = 'CS101,student,2026-03-01,2026-11-01,active,2026-02-01';

    public function testAFixedRejectsFileCanBeImportedAgain(): void
    {
        // The input has its own "line" and "message" columns, which must survive unchanged.
        $original = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at,'
            . "line,message\n"
            . 'ok@example.com,Ana,Smith,' . self::ROW . ",7,hello\n"
            . 'typo@example,Ben,Jones,' . self::ROW . ",8,fix me\n"
            . 'shifted@example.com,Cy,Ward,' . self::ROW . ",9,x,overflow\n";

        $rejects = $this->rejectsOf($original);
        $lines = explode("\r\n", rtrim($rejects, "\r\n"));
        self::assertCount(3, $lines, 'header + 2 rejected rows');
        self::assertStringEndsWith(
            '"line","message","_line","_physical_line","_action","_reason","_message","_extra_fields"',
            $lines[0],
        );
        self::assertStringEndsWith(
            '"8","fix me","2","3","skip","invalid_email","email ""typo@example"" domain has no dot",""',
            $lines[1],
        );
        self::assertStringEndsWith(
            '"9","x","3","4","skip","missing_field",'
            . '"row has 12 fields but the header has 11, so its columns cannot be trusted","[""overflow""]"',
            $lines[2],
        );

        $fixed = str_replace('typo@example', 'typo@example.com', $rejects);
        $sink = new CollectingSink();
        $this->service()->preview($this->temporaryFile($fixed), 'rejects.csv', Origin::Cli, $sink, $sink);

        self::assertSame(['1 create ok', '2 create ok'], $sink->summary());
    }

    public function testRowsWithoutTheTrailingNotesFieldAreImportedAndRejectsArePaddedToTheHeader(): void
    {
        $csv = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at,notes' . "\n"
            . 'ok@example.com,Ana,Smith,' . self::ROW . "\n"
            . 'typo@example,Ben,Jones,' . self::ROW . "\n";

        self::assertSame(['1 create ok', '2 skip invalid_email'], $this->preview($csv)->summary());
        $lines = explode("\r\n", rtrim($this->rejectsOf($csv), "\r\n"));
        self::assertStringStartsWith(
            '"typo@example","Ben","Jones","CS101","student","2026-03-01","2026-11-01","active","2026-02-01","","2",',
            $lines[1],
        );
    }

    private function rejectsOf(string $csv): string
    {
        $stream = fopen('php://memory', 'w+b');
        self::assertIsResource($stream);
        $writer = new RejectsCsvWriter($stream);
        $this->service()->preview($this->temporaryFile($csv), 'original.csv', Origin::Cli, $writer, null);
        $writer->finish();
        rewind($stream);

        return (string) stream_get_contents($stream);
    }
}
