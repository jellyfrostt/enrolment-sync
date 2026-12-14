<?php

declare(strict_types=1);

namespace EnrolmentSync\Csv;

use EnrolmentSync\Exception\CsvFormatException;
use EnrolmentSync\Exception\FileException;

/**
 * One streaming pass over the raw bytes: SHA-256 of the file, its encoding (BOM, else
 * UTF-8 if every byte sequence is valid, else Windows-1252) and whether it uses
 * old Mac CR-only line endings. A file with a BOM must be valid in the encoding it names.
 */
final readonly class FileProbe
{
    private const int CHUNK_BYTES = 65536;

    private function __construct(
        public string $sha256,
        public Encoding $encoding,
        public int $bomLength,
        public bool $crOnlyLineEndings,
    ) {
    }

    /**
     * @throws FileException when the file cannot be read or is empty
     * @throws CsvFormatException when a BOM promises an encoding the bytes do not have
     */
    public static function of(string $path): self
    {
        $handle = self::openForReading($path);
        $hash = hash_init('sha256');
        $encoding = null;
        $bomLength = 0;
        $validUtf8 = true;
        $carry = '';
        $sawLf = false;
        $sawCr = false;
        $size = 0;
        $utf16 = null;

        while (($chunk = fread($handle, self::CHUNK_BYTES)) !== false && $chunk !== '') {
            hash_update($hash, $chunk);
            if ($size === 0) {
                [$encoding, $bomLength] = self::bom($chunk);
                $chunk = substr($chunk, $bomLength);
                $utf16 = $encoding === Encoding::Utf16Le || $encoding === Encoding::Utf16Be
                    ? new Utf16Validator($encoding)
                    : null;
            }
            $size += strlen($chunk) + ($size === 0 ? $bomLength : 0);
            if ($utf16 !== null) {
                $utf16->check($chunk);
                continue;
            }
            $sawLf = $sawLf || str_contains($chunk, "\n");
            $sawCr = $sawCr || str_contains($chunk, "\r");
            if ($validUtf8) {
                [$validUtf8, $carry] = self::checkUtf8($carry . $chunk);
            }
        }
        fclose($handle);

        if ($size === 0) {
            throw new FileException(sprintf('File "%s" is empty.', $path));
        }
        $validUtf8 = $validUtf8 && $carry === '';
        if ($encoding === Encoding::Utf8 && !$validUtf8) {
            throw new CsvFormatException('The file starts with a UTF-8 byte order mark but is not valid UTF-8.');
        }
        $utf16?->finish();

        return new self(
            hash_final($hash),
            $encoding ?? ($validUtf8 ? Encoding::Utf8 : Encoding::Windows1252),
            $bomLength,
            $sawCr && !$sawLf,
        );
    }

    /**
     * @return resource
     */
    public static function openForReading(string $path)
    {
        if (is_dir($path)) {
            throw new FileException(sprintf('"%s" is a directory, not a file.', $path));
        }
        if (!is_file($path)) {
            throw new FileException(sprintf('File "%s" does not exist.', $path));
        }
        $handle = is_readable($path) ? @fopen($path, 'rb') : false;
        if ($handle === false) {
            throw new FileException(sprintf('File "%s" is not readable.', $path));
        }

        return $handle;
    }

    /**
     * @return array{?Encoding, int}
     */
    private static function bom(string $start): array
    {
        return match (true) {
            str_starts_with($start, "\xEF\xBB\xBF") => [Encoding::Utf8, 3],
            str_starts_with($start, "\xFF\xFE") => [Encoding::Utf16Le, 2],
            str_starts_with($start, "\xFE\xFF") => [Encoding::Utf16Be, 2],
            default => [null, 0],
        };
    }

    /**
     * Checks $bytes except a possibly incomplete multi-byte sequence at the end, which is
     * returned as carry for the next chunk.
     *
     * @return array{bool, string}
     */
    private static function checkUtf8(string $bytes): array
    {
        $length = strlen($bytes);
        $cut = 0;
        for ($back = 1; $back <= min(3, $length); $back++) {
            $byte = ord($bytes[$length - $back]);
            if (($byte & 0xC0) === 0x80) {
                continue; // continuation byte, keep looking for the lead byte
            }
            if ($byte >= 0xC0) {
                $needed = $byte >= 0xF0 ? 4 : ($byte >= 0xE0 ? 3 : 2);
                $cut = $needed > $back ? $back : 0;
            }
            break;
        }

        return [mb_check_encoding(substr($bytes, 0, $length - $cut), 'UTF-8'), substr($bytes, $length - $cut)];
    }
}
