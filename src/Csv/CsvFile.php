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
     * @throws FileException
     * @throws CsvFormatException
     */
    public static function open(string $path): self
    {
        $probe = FileProbe::of($path);
        [$delimiter, $hasSepLine] = self::detectDelimiter($path, $probe);
        $reader = self::readerAtHeader($path, $probe, $delimiter, $hasSepLine);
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
        $reader = self::readerAtHeader($this->path, $this->probe, $this->delimiter, $this->hasSepLine);
        try {
            self::nextNonBlank($reader);
            $line = 0;
            while (($next = self::nextNonBlank($reader)) !== null) {
                yield new CsvRecord(++$line, $next[1], $next[0]);
            }
        } finally {
            $reader->close();
        }
    }

    /**
     * @return array{list<string>, int}|null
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

    private static function readerAtHeader(
        string $path,
        FileProbe $probe,
        string $delimiter,
        bool $hasSepLine,
    ): RecordReader {
        $reader = new RecordReader(self::openDecoded($path, $probe), $delimiter);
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
    private static function detectDelimiter(string $path, FileProbe $probe): array
    {
        $stream = self::openDecoded($path, $probe);
        try {
            $first = fgets($stream, RecordReader::MAX_RECORD_BYTES);
            if ($first !== false && preg_match('/^sep=(.)\r?\n?$/i', $first, $m) === 1) {
                return [$m[1], true];
            }
            while ($first !== false && trim($first) === '') {
                $first = fgets($stream, RecordReader::MAX_RECORD_BYTES);
            }
        } finally {
            fclose($stream);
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
     * @return resource a stream that yields UTF-8 with LF or CRLF line endings
     */
    private static function openDecoded(string $path, FileProbe $probe)
    {
        $filters = [Windows1252Filter::NAME => Windows1252Filter::class, CrToLfFilter::NAME => CrToLfFilter::class];
        foreach ($filters as $name => $class) {
            if (!in_array($name, stream_get_filters(), true)) {
                stream_filter_register($name, $class);
            }
        }

        $stream = FileProbe::openForReading($path);
        fseek($stream, $probe->bomLength);
        $filter = match ($probe->encoding) {
            Encoding::Utf8 => null,
            Encoding::Utf16Le => 'convert.iconv.UTF-16LE/UTF-8',
            Encoding::Utf16Be => 'convert.iconv.UTF-16BE/UTF-8',
            Encoding::Windows1252 => Windows1252Filter::NAME,
        };
        if ($filter !== null) {
            stream_filter_append($stream, $filter, STREAM_FILTER_READ);
        }
        if ($probe->crOnlyLineEndings) {
            stream_filter_append($stream, CrToLfFilter::NAME, STREAM_FILTER_READ);
        }

        return $stream;
    }
}
