<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Csv;

use EnrolmentSync\Csv\CsvFile;
use EnrolmentSync\Csv\CsvRecord;
use EnrolmentSync\Csv\Encoding;
use EnrolmentSync\Exception\CsvFormatException;
use EnrolmentSync\Exception\FileException;
use EnrolmentSync\Tests\Support\TemporaryFiles;
use EnrolmentSync\Tests\Support\Utf16Files;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CsvFileTest extends TestCase
{
    use TemporaryFiles;

    private const string HEADER
        = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';
    private const string ROW = 'a@example.com,Zoë,Doe,CS101,student,2026-03-01,2026-11-01,active,2026-02-01';

    public function testReadsTheSampleWithCrlfAndAnExtraColumn(): void
    {
        $file = CsvFile::open(__DIR__ . '/../../../sample/enrolments_sample.csv');
        $records = $this->records($file);

        self::assertCount(36, $records);
        self::assertSame(Encoding::Utf8, $file->probe->encoding);
        self::assertSame(',', $file->delimiter);
        self::assertSame('notes', $file->columns->header[9]);
        self::assertSame([1, 2], [$records[0]->line, $records[0]->physicalLine]);
        self::assertSame([36, 37], [$records[35]->line, $records[35]->physicalLine]);
        self::assertSame('', $records[0]->values[9], 'the CRLF line ending is not part of the last field');
        self::assertSame('user1@example.com', $file->columns->value($records[0], 'email'));
        self::assertSame(hash_file('sha256', __DIR__ . '/../../../sample/enrolments_sample.csv'), $file->sha256());
    }

    /**
     * @return iterable<string, array{string, Encoding}>
     */
    public static function encodings(): iterable
    {
        $utf8 = self::HEADER . "\n" . self::ROW . "\n";
        yield 'UTF-8 without BOM' => [$utf8, Encoding::Utf8];
        yield 'UTF-8 with BOM' => ["\xEF\xBB\xBF" . $utf8, Encoding::Utf8];
        yield 'UTF-16LE with BOM' => ["\xFF\xFE" . mb_convert_encoding($utf8, 'UTF-16LE', 'UTF-8'), Encoding::Utf16Le];
        yield 'UTF-16BE with BOM' => ["\xFE\xFF" . mb_convert_encoding($utf8, 'UTF-16BE', 'UTF-8'), Encoding::Utf16Be];
        yield 'Windows-1252' => [mb_convert_encoding($utf8, 'Windows-1252', 'UTF-8'), Encoding::Utf8];
        yield 'CR-only line endings' => [str_replace("\n", "\r", $utf8), Encoding::Utf8];
    }

    #[DataProvider('encodings')]
    public function testDecodesEncodingsToUtf8(string $bytes, Encoding $expected): void
    {
        $file = CsvFile::open($this->temporaryFile($bytes));
        $records = $this->records($file);

        self::assertSame($expected, $file->probe->encoding);
        self::assertSame('email', $file->columns->header[0]);
        self::assertCount(1, $records);
        self::assertSame('Zoë', $records[0]->values[1]);
        self::assertSame('2026-02-01', $records[0]->values[8]);
    }

    public function testWindows1252SpecialCharactersAndUndefinedBytes(): void
    {
        $bytes = self::HEADER . "\n"
            . "x@example.com,Ren\xE9e \x80\x81,O\x92Neil,CS101,student,2026-03-01,2026-11-01,active,2026-02-01\n";

        $records = $this->records(CsvFile::open($this->temporaryFile($bytes)));

        self::assertSame("Renée €\u{0081}", $records[0]->values[1]);
        self::assertSame('O’Neil', $records[0]->values[2]);
    }

    public function testOnlyRecordsThatAreNotValidUtf8AreReadAsWindows1252(): void
    {
        $row = 'x@example.com,%s,%s,CS101,student,2026-03-01,2026-11-01,active,2026-02-01';
        $bytes = self::HEADER . "\n"
            . sprintf($row, 'José', 'Núñez') . "\n"
            . sprintf($row, "Zo\xEB", "O\x92Brien") . "\n"
            . sprintf($row, 'José', 'Ōtaki') . "\n";

        $records = $this->records(CsvFile::open($this->temporaryFile($bytes)));

        $firstNames = array_map(static fn (CsvRecord $r): string => $r->values[1], $records);
        self::assertSame(['José', 'Zoë', 'José'], $firstNames);
        self::assertSame('O’Brien', $records[1]->values[2]);
        self::assertSame('Ōtaki', $records[2]->values[2]);
        self::assertSame([false, true, false], array_map(
            static fn (CsvRecord $r): bool => $r->decodedAsWindows1252,
            $records,
        ));
    }

    public function testMultiByteCharacterAcrossTheProbeChunkBoundaryIsStillUtf8(): void
    {
        $padding = str_repeat('a', 65536 - strlen(self::HEADER . "\n") - 1);
        $bytes = self::HEADER . "\n" . $padding . 'é'
            . "@example.com,Jo,Doe,CS101,student,2026-03-01,2026-11-01,active,2026-02-01\n";

        $file = CsvFile::open($this->temporaryFile($bytes));

        self::assertSame(Encoding::Utf8, $file->probe->encoding);
        self::assertStringEndsWith('aé@example.com', $this->records($file)[0]->values[0]);
    }

    public function testInvalidUtf8AfterAUtf8BomIsAFileError(): void
    {
        $this->expectException(CsvFormatException::class);

        CsvFile::open($this->temporaryFile("\xEF\xBB\xBF" . self::HEADER . "\nZo\xEB\n"));
    }

    public function testInvalidUtf16IsAFileErrorNamingTheLineInsteadOfAnEarlyEndOfFile(): void
    {
        $bytes = Utf16Files::enrolments(2000, corruptRow: 1500);

        $this->expectException(CsvFormatException::class);
        $this->expectExceptionMessage('is not valid UTF-16LE near line 1501');

        $this->records(CsvFile::open($this->temporaryFile($bytes)));
    }

    public function testLoneSurrogateAtTheEndOfAUtf16FileIsAFileError(): void
    {
        $bytes = "\xFE\xFF" . mb_convert_encoding(self::HEADER . "\n", 'UTF-16BE', 'UTF-8') . "\xD8\x00";

        $this->expectException(CsvFormatException::class);
        $this->expectExceptionMessage('is not valid UTF-16BE near line 2');

        CsvFile::open($this->temporaryFile($bytes));
    }

    public function testUtf16WithAnOddNumberOfBytesIsAFileError(): void
    {
        $bytes = "\xFF\xFE" . mb_convert_encoding(self::HEADER . "\n", 'UTF-16LE', 'UTF-8') . 'x';

        $this->expectException(CsvFormatException::class);
        $this->expectExceptionMessage('odd number of bytes');

        CsvFile::open($this->temporaryFile($bytes));
    }

    public function testSurrogatePairAcrossTheProbeChunkBoundaryIsValidUtf16(): void
    {
        $header = mb_convert_encoding(self::HEADER . "\n", 'UTF-16LE', 'UTF-8');
        // BOM + header + padding puts the pair's high surrogate in the last two bytes of the first 64 KiB.
        $padding = str_repeat('a', intdiv(65536 - 2 - strlen($header) - 2, 2));
        $bytes = "\xFF\xFE" . $header . mb_convert_encoding($padding . "\u{1F600}@example.com,Jo,Doe,CS101,student,"
            . "2026-03-01,2026-11-01,active,2026-02-01\n", 'UTF-16LE', 'UTF-8');

        $records = $this->records(CsvFile::open($this->temporaryFile($bytes)));

        self::assertStringEndsWith("a\u{1F600}@example.com", $records[0]->values[0]);
    }

    public function testEveryPassReadsTheBytesThatWereHashedEvenWhenTheFileChanges(): void
    {
        $original = self::HEADER . "\n" . self::ROW . "\n";
        $path = $this->temporaryFile($original);
        $file = CsvFile::open($path);

        file_put_contents($path, self::HEADER . "\n" . str_replace('student', 'teacher', self::ROW) . "\n" . self::ROW);
        $firstPass = $this->records($file);
        $secondPass = $this->records($file);

        self::assertSame(hash('sha256', $original), $file->sha256());
        self::assertCount(1, $firstPass);
        self::assertSame('student', $firstPass[0]->values[4]);
        self::assertEquals($firstPass, $secondPass);
    }

    public function testThePrivateCopyIsDeletedWhenTheFileIsReleased(): void
    {
        $file = CsvFile::open($this->temporaryFile(self::HEADER . "\n" . self::ROW . "\n"));
        $copy = $file->probe->copyPath();
        self::assertFileExists($copy);

        unset($file);

        self::assertFileDoesNotExist($copy);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function delimiters(): iterable
    {
        yield 'semicolon' => [';', ''];
        yield 'tab' => ["\t", ''];
        yield 'pipe' => ['|', ''];
        yield 'sep= line' => [';', "sep=;\r\n"];
        yield 'sep= line with tab' => ["\t", "sep=\t\n"];
    }

    #[DataProvider('delimiters')]
    public function testDetectsTheDelimiter(string $delimiter, string $preamble): void
    {
        $bytes = $preamble . str_replace(',', $delimiter, self::HEADER . "\n" . self::ROW . "\n");

        $file = CsvFile::open($this->temporaryFile($bytes));
        $records = $this->records($file);

        self::assertSame($delimiter, $file->delimiter);
        self::assertCount(9, $records[0]->values);
        self::assertSame($preamble === '' ? 2 : 3, $records[0]->physicalLine, 'the sep= line is a physical line');
        self::assertSame(1, $records[0]->line);
    }

    public function testDelimiterInsideQuotesDoesNotCountWhenSniffing(): void
    {
        $header = '"a;b;c;d;e;f;g;h;i;j",' . self::HEADER;

        self::assertSame(',', CsvFile::open($this->temporaryFile($header . "\n"))->delimiter);
    }

    public function testQuotedFieldsWithDelimitersNewlinesAndEscapedQuotes(): void
    {
        $bytes = self::HEADER . ",notes\r\n"
            . self::ROW . ",\"line one\r\nline \"\"two\"\", with comma\"\r\n"
            . self::ROW . ",\"C:\\path\\\"\r\n"
            . self::ROW . ",\"\n\n\"\r\n"
            . self::ROW . ",last\r\n";

        $records = $this->records(CsvFile::open($this->temporaryFile($bytes)));

        self::assertSame("line one\r\nline \"two\", with comma", $records[0]->values[9]);
        self::assertSame([1, 2], [$records[0]->line, $records[0]->physicalLine]);
        self::assertSame('C:\\path\\', $records[1]->values[9], 'backslash is not an escape character');
        self::assertSame([2, 4], [$records[1]->line, $records[1]->physicalLine]);
        self::assertSame("\n\n", $records[2]->values[9]);
        self::assertSame([3, 5], [$records[2]->line, $records[2]->physicalLine]);
        self::assertSame([4, 8], [$records[3]->line, $records[3]->physicalLine]);
    }

    public function testCrLfAndCrOutsideQuotesAllEndARecordAndCountAsALine(): void
    {
        $bytes = self::HEADER . ",notes\n"
            . self::ROW . ",one\r"
            . self::ROW . ",two\n"
            . self::ROW . ",\"a\rb\r\nc\"\r\n"
            . self::ROW . ',four';

        $records = $this->records(CsvFile::open($this->temporaryFile($bytes)));

        self::assertSame(['one', 'two', "a\rb\r\nc", 'four'], array_map(
            static fn (CsvRecord $record): string => $record->values[9],
            $records,
        ));
        self::assertSame([2, 3, 4, 7], array_map(static fn (CsvRecord $r): int => $r->physicalLine, $records));
    }

    public function testCrLfSplitAcrossReadChunksIsOneLineBreak(): void
    {
        $header = self::HEADER . ",notes\r\n";
        $long = self::ROW . ',' . str_repeat('x', 65536 - strlen($header) - strlen(self::ROW) - 2);
        $bytes = $header . $long . "\r\n" . self::ROW . ",next\r\n";
        self::assertSame("\r", $bytes[65535], 'the CR is the last byte of the first 64 KiB');

        $records = $this->records(CsvFile::open($this->temporaryFile($bytes)));

        self::assertCount(2, $records);
        self::assertSame([3, 'next'], [$records[1]->physicalLine, $records[1]->values[9]]);
    }

    public function testStrayQuoteInsideAnUnquotedFieldIsALiteralCharacter(): void
    {
        $bytes = self::HEADER . "\n" . str_replace('Doe', 'O"Brien', self::ROW) . "\n" . self::ROW . "\n";

        $records = $this->records(CsvFile::open($this->temporaryFile($bytes)));

        self::assertCount(2, $records);
        self::assertSame('O"Brien', $records[0]->values[2]);
    }

    public function testBlankAndAllEmptyRecordsAreNotDataRows(): void
    {
        $bytes = "\n\n" . self::HEADER . "\n\n" . self::ROW . "\n,,,,,,,,\n  ,\t, \n" . self::ROW . "\n\n";

        $records = $this->records(CsvFile::open($this->temporaryFile($bytes)));

        self::assertCount(2, $records);
        self::assertSame([1, 5], [$records[0]->line, $records[0]->physicalLine]);
        self::assertSame([2, 8], [$records[1]->line, $records[1]->physicalLine]);
    }

    public function testHeaderNamesAreMatchedByAliasCaseAndPunctuationInAnyOrder(): void
    {
        $header = 'Last Modified;STATE;End-Date;start_date;Role Name;Course;SURNAME;given name;E-Mail;Notes';
        $bytes = $header . "\n2026-02-01;active;2026-11-01;2026-03-01;student;CS101;Doe;Jo;jo@example.com;x\n";

        $file = CsvFile::open($this->temporaryFile($bytes));
        $record = $this->records($file)[0];

        self::assertSame('jo@example.com', $file->columns->value($record, 'email'));
        self::assertSame('Jo', $file->columns->value($record, 'first_name'));
        self::assertSame('Doe', $file->columns->value($record, 'last_name'));
        self::assertSame('CS101', $file->columns->value($record, 'course_code'));
        self::assertSame('2026-02-01', $file->columns->value($record, 'source_updated_at'));
        self::assertSame(10, $file->columns->headerCount());
    }

    public function testMissingRequiredColumnIsAFileError(): void
    {
        $this->expectException(CsvFormatException::class);
        $this->expectExceptionMessage('Missing required column(s): role, status.');

        CsvFile::open($this->temporaryFile(
            "email,first_name,last_name,course_code,starts_at,ends_at,source_updated_at\n",
        ));
    }

    public function testHeaderNamesInFileErrorsShowControlCharactersEscaped(): void
    {
        $this->expectException(CsvFormatException::class);
        $this->expectExceptionMessage('Found: "email", "na\\u0000me".');

        CsvFile::open($this->temporaryFile("email,na\x00me\n"));
    }

    public function testTwoColumnsWithTheSameMeaningAreAFileError(): void
    {
        $this->expectException(CsvFormatException::class);
        $this->expectExceptionMessage('Columns "email" and "Mail" both map to email.');

        CsvFile::open($this->temporaryFile(self::HEADER . ",Mail\n"));
    }

    public function testRecordsKeepTheirOwnFieldCount(): void
    {
        $bytes = self::HEADER . "\na@example.com,Jo\n" . self::ROW . ",extra,more\n";

        $records = $this->records(CsvFile::open($this->temporaryFile($bytes)));

        self::assertCount(2, $records[0]->values);
        self::assertCount(11, $records[1]->values);
    }

    public function testUnterminatedQuoteIsAFileErrorNamingTheStartLine(): void
    {
        $bytes = self::HEADER . "\n" . self::ROW . "\n" . 'b@example.com,"Jo,Doe' . "\n" . self::ROW . "\n";

        $this->expectException(CsvFormatException::class);
        $this->expectExceptionMessage('Unterminated quoted field in the record starting on line 3.');

        $this->records(CsvFile::open($this->temporaryFile($bytes)));
    }

    public function testOversizedRecordIsAFileError(): void
    {
        $bytes = self::HEADER . "\n" . self::ROW . "\n\"" . str_repeat('x', 1_100_000) . "\"\n";

        $this->expectException(CsvFormatException::class);
        $this->expectExceptionMessage('The record starting on line 3 is larger than 1 MiB.');

        $this->records(CsvFile::open($this->temporaryFile($bytes)));
    }

    public function testHeaderOnlyFileHasNoRows(): void
    {
        self::assertSame([], $this->records(CsvFile::open($this->temporaryFile(self::HEADER . "\r\n"))));
    }

    public function testZeroByteFileIsAFileError(): void
    {
        $this->expectException(FileException::class);
        $this->expectExceptionMessage('is empty');

        CsvFile::open($this->temporaryFile(''));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function headerlessFiles(): iterable
    {
        yield 'only a BOM' => ["\xEF\xBB\xBF"];
        yield 'only blank lines' => ["\n\r\n\n"];
        yield 'only a sep= line' => ["sep=;\n"];
    }

    #[DataProvider('headerlessFiles')]
    public function testFileWithoutHeaderIsAFileError(string $bytes): void
    {
        $this->expectException(CsvFormatException::class);
        $this->expectExceptionMessage('no header row');

        CsvFile::open($this->temporaryFile($bytes));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function utf16WithoutBom(): iterable
    {
        yield 'little endian' => ['UTF-16LE'];
        yield 'big endian' => ['UTF-16BE'];
    }

    #[DataProvider('utf16WithoutBom')]
    public function testUtf16WithoutAByteOrderMarkIsAClearFileError(string $encoding): void
    {
        $bytes = mb_convert_encoding(self::HEADER . "\r\n" . self::ROW . "\r\n", $encoding, 'UTF-8');

        $this->expectException(CsvFormatException::class);
        $this->expectExceptionMessage(
            'The file looks like UTF-16 without a byte order mark (every other byte at its start is a NUL'
            . ' byte). Save it as UTF-8, or as UTF-16 with a byte order mark, and import it again.',
        );

        CsvFile::open($this->temporaryFile($bytes));
    }

    public function testMissingFileIsAFileError(): void
    {
        $this->expectException(FileException::class);
        $this->expectExceptionMessage('does not exist');

        CsvFile::open('/nonexistent/enrolments.csv');
    }

    public function testADeviceIsNotARegularFile(): void
    {
        $this->expectException(FileException::class);
        $this->expectExceptionMessage('"/dev/null" is not a regular file.');

        CsvFile::open('/dev/null');
    }

    public function testDirectoryIsAFileError(): void
    {
        $this->expectException(FileException::class);
        $this->expectExceptionMessage('is a directory');

        CsvFile::open(__DIR__);
    }

    /**
     * @return list<CsvRecord>
     */
    private function records(CsvFile $file): array
    {
        return iterator_to_array($file->records(), false);
    }
}
