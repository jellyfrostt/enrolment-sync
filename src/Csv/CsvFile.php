<?php

declare(strict_types=1);

namespace EnrolmentSync\Csv;

use EnrolmentSync\Exception\CsvFormatException;
use EnrolmentSync\Exception\FileException;
use EnrolmentSync\Validation\Text;
use Generator;

/**
 * An opened, understood CSV file: encoding, delimiter and header are known, and
 * records() can stream the data rows any number of times (the planner reads twice).
 * Every read uses the probe's private copy, never the original path (see FileProbe).
 */
final readonly class CsvFile
{
    private function __construct(
        public string $path,
        public FileProbe $probe,
        public string $delimiter,
        private bool $hasSepLine,
        public ColumnMap $columns,
    ) {
    }

    /**
     * @param ?string $name what error messages call the file (default: its path); see FileProbe::of()
     * @throws FileException
     * @throws CsvFormatException
     */
    public static function open(string $path, ?string $name = null): self
    {
        $probe = FileProbe::of($path, $name);
        [$delimiter, $hasSepLine] = self::detectDelimiter($probe);
        $reader = self::readerAtHeader($probe, $delimiter, $hasSepLine);
        $header = self::nextNonBlank($reader);
        $reader->close();
        if ($header === null) {
            throw new CsvFormatException('The file has no header row.');
        }

        return new self($path, $probe, $delimiter, $hasSepLine, ColumnMap::fromHeader($header[0]));
    }

    public function sha256(): string
    {
        return $this->probe->sha256;
    }

    /**
     * @return Generator<int, CsvRecord> data records in file order; all-empty records are left out
     * @throws CsvFormatException
     */
    public function records(): Generator
    {
        $reader = self::readerAtHeader($this->probe, $this->delimiter, $this->hasSepLine);
        try {
            self::nextNonBlank($reader);
            $line = 0;
            while (($next = self::nextNonBlank($reader)) !== null) {
                [$values, $physicalLine, $windows1252] = $next;
                yield new CsvRecord(++$line, $physicalLine, $values, $windows1252);
            }
        } finally {
            $reader->close();
        }
    }

    /**
     * @return array{list<string>, int, bool}|null
     */
    private static function nextNonBlank(RecordReader $reader): ?array
    {
        while (($next = $reader->next()) !== null) {
            foreach ($next[0] as $value) {
                if (Text::trim($value) !== '') {
                    return $next;
                }
            }
        }

        return null;
    }

    private static function readerAtHeader(FileProbe $probe, string $delimiter, bool $hasSepLine): RecordReader
    {
        $reader = new RecordReader(self::openDecoded($probe), $delimiter);
        if ($hasSepLine) {
            $reader->skipLine();
        }

        return $reader;
    }

    /**
     * An Excel "sep=;" first line names the delimiter. Otherwise the most frequent candidate
     * outside quotes in the first non-blank line wins; ties and no candidates mean ",".
     *
     * @return array{string, bool}
     */
    private static function detectDelimiter(FileProbe $probe): array
    {
        $lines = new LineReader(self::openDecoded($probe), RecordReader::MAX_RECORD_BYTES);
        try {
            $first = $lines->next();
            if ($first !== null && preg_match('/^sep=([^\r\n])\r?\n?$/i', $first, $m) === 1) {
                return [$m[1], true];
            }
            while ($first !== null && trim($first) === '') {
                $first = $lines->next();
            }
        } finally {
            $lines->close();
        }

        $unquoted = preg_replace('/"[^"]*"/', '', (string) $first) ?? '';
        $best = ',';
        foreach ([';', "\t", '|'] as $candidate) {
            if (substr_count($unquoted, $candidate) > substr_count($unquoted, $best)) {
                $best = $candidate;
            }
        }

        return [$best, false];
    }

    /**
     * @return resource a stream that yields UTF-8, or for a file without a BOM its raw bytes
     */
    private static function openDecoded(FileProbe $probe)
    {
        $stream = $probe->openCopy();
        fseek($stream, $probe->bomLength);
        $filter = match ($probe->encoding) {
            Encoding::Utf8 => null,
            Encoding::Utf16Le => 'convert.iconv.UTF-16LE/UTF-8',
            Encoding::Utf16Be => 'convert.iconv.UTF-16BE/UTF-8',
        };
        if ($filter !== null) {
            stream_filter_append($stream, $filter, STREAM_FILTER_READ);
        }

        return $stream;
    }
}
