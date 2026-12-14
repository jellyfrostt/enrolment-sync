<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Csv;

use EnrolmentSync\Csv\LineReader;
use EnrolmentSync\Exception\CsvFormatException;
use EnrolmentSync\Tests\Support\Utf16Files;
use PHPUnit\Framework\TestCase;

final class LineReaderTest extends TestCase
{
    public function testSplitsOnCrLfLfAndCrAndKeepsEachLineEnding(): void
    {
        $lines = new LineReader(self::stream("a\r\nb\nc\rd"), 100);

        self::assertSame(["a\r\n", "b\n", "c\r", 'd'], self::readAll($lines));
        self::assertSame(4, $lines->linesRead());
    }

    public function testWithoutALineEndingInSightAtMostTheLimitIsBuffered(): void
    {
        self::assertSame(['abc', 'def', 'gh'], self::readAll(new LineReader(self::stream('abcdefgh'), 3)));
    }

    public function testAReadFailureIsAFileErrorAndNeverLooksLikeTheEndOfTheFile(): void
    {
        // Bypasses FileProbe's validation, as if a stream filter failed for another reason.
        $stream = self::stream(Utf16Files::enrolments(3, corruptRow: 2));
        stream_filter_append($stream, 'convert.iconv.UTF-16LE/UTF-8', STREAM_FILTER_READ);

        $this->expectException(CsvFormatException::class);
        $this->expectExceptionMessage('The file could not be read after line 0');

        self::readAll(new LineReader($stream, 1000));
    }

    /**
     * @return list<string>
     */
    private static function readAll(LineReader $lines): array
    {
        $all = [];
        while (($line = $lines->next()) !== null) {
            $all[] = $line;
        }

        return $all;
    }

    /**
     * @return resource
     */
    private static function stream(string $bytes)
    {
        $stream = fopen('php://memory', 'w+b');
        self::assertIsResource($stream);
        fwrite($stream, $bytes);
        rewind($stream);

        return $stream;
    }
}
