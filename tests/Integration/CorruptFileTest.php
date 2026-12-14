<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Exception\CsvFormatException;
use EnrolmentSync\Tests\Support\IntegrationTestCase;
use EnrolmentSync\Tests\Support\Utf16Files;

/**
 * A file that cannot be decoded completely must be refused as a whole. Reading it up to the bad
 * bytes and treating that as the end of the file would make every later row a removal.
 */
final class CorruptFileTest extends IntegrationTestCase
{
    public function testInvalidUtf16IsRefusedAndRemovesNothing(): void
    {
        $this->apply(Utf16Files::enrolments(2000));
        self::assertSame(2000, $this->intScalar('SELECT count(*) FROM enrolments'));

        try {
            $this->apply(Utf16Files::enrolments(2000, corruptRow: 1500));
            self::fail('a file with invalid UTF-16 must not be applied');
        } catch (CsvFormatException $e) {
            self::assertStringContainsString('near line 1501', $e->getMessage());
        }

        self::assertSame(2000, $this->intScalar('SELECT count(*) FROM enrolments'));
        self::assertSame(1, $this->intScalar('SELECT count(*) FROM import_runs'));
    }

    public function testCliExitsWithThreeForInvalidUtf16(): void
    {
        $file = $this->temporaryFile(Utf16Files::enrolments(2000, corruptRow: 1500));

        $result = self::runCli(['import', '--file', $file, '--dry-run', '--format=json']);

        self::assertSame(3, $result->exitCode, $result->stderr);
        self::assertSame('', $result->stdout);
        self::assertStringContainsString('near line 1501', $result->stderr);
        self::assertStringNotContainsString('iconv', $result->stderr);
    }
}
