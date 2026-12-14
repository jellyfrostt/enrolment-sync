<?php

declare(strict_types=1);

namespace EnrolmentSync\Csv;

use EnrolmentSync\Exception\CsvFormatException;

/**
 * Checks UTF-16 bytes chunk by chunk, so an invalid sequence is a file error before any row
 * is read. (PHP's iconv stream filter stops at the first invalid sequence, and the rest of the
 * file would silently look like the end of the file.)
 *
 * A chunk can end in the middle of a code unit (odd byte) or between the two halves of a
 * surrogate pair; those bytes are carried over to the next chunk.
 */
final class Utf16Validator
{
    private string $carry = '';

    /** Line on which the carried bytes start (1-based), for the error message. */
    private int $line = 1;

    public function __construct(private readonly Encoding $encoding)
    {
        assert($encoding === Encoding::Utf16Le || $encoding === Encoding::Utf16Be);
    }

    /**
     * @throws CsvFormatException
     */
    public function check(string $bytes): void
    {
        $bytes = $this->carry . $bytes;
        $whole = strlen($bytes) - strlen($bytes) % 2;
        if ($whole >= 2 && self::isHighSurrogate($this->unitAt($bytes, $whole - 2))) {
            $whole -= 2; // its low surrogate may start the next chunk
        }
        $units = substr($bytes, 0, $whole);
        $this->carry = substr($bytes, $whole);

        if (!mb_check_encoding($units, $this->encoding->value)) {
            $validPrefix = substr($units, 0, $this->firstInvalidUnit($units));

            throw $this->invalidNear($this->line + $this->lineBreaks($validPrefix));
        }
        $this->line += $this->lineBreaks($units);
    }

    /**
     * @throws CsvFormatException
     */
    public function finish(): void
    {
        if (strlen($this->carry) % 2 === 1) {
            throw new CsvFormatException('The file has a UTF-16 byte order mark but an odd number of bytes.');
        }
        if ($this->carry !== '') {
            throw $this->invalidNear($this->line); // a high surrogate without its low half
        }
    }

    /** Byte offset of the first unpaired surrogate (only called once the chunk is known to be invalid). */
    private function firstInvalidUnit(string $units): int
    {
        $length = strlen($units);
        for ($offset = 0; $offset < $length; $offset += 2) {
            $unit = $this->unitAt($units, $offset);
            $next = $offset + 2 < $length ? $this->unitAt($units, $offset + 2) : 0;
            if (self::isHighSurrogate($unit) && self::isLowSurrogate($next)) {
                $offset += 2; // a valid pair
            } elseif (self::isHighSurrogate($unit) || self::isLowSurrogate($unit)) {
                return $offset;
            }
        }

        return $length;
    }

    private function unitAt(string $bytes, int $offset): int
    {
        $high = $this->encoding === Encoding::Utf16Be ? $offset : $offset + 1;
        $low = $this->encoding === Encoding::Utf16Be ? $offset + 1 : $offset;

        return ord($bytes[$high]) << 8 | ord($bytes[$low]);
    }

    /** CRLF, LF and CR each end a line. (A CRLF split across two chunks counts twice: the line is approximate.) */
    private function lineBreaks(string $validUnits): int
    {
        return (int) preg_match_all('/\r\n?|\n/', mb_convert_encoding($validUnits, 'UTF-8', $this->encoding->value));
    }

    private function invalidNear(int $line): CsvFormatException
    {
        return new CsvFormatException(sprintf(
            'The file has a %1$s byte order mark but is not valid %1$s near line %2$d.',
            $this->encoding->value,
            $line,
        ));
    }

    private static function isHighSurrogate(int $unit): bool
    {
        return $unit >= 0xD800 && $unit <= 0xDBFF;
    }

    private static function isLowSurrogate(int $unit): bool
    {
        return $unit >= 0xDC00 && $unit <= 0xDFFF;
    }
}
