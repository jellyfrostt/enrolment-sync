<?php

declare(strict_types=1);

namespace EnrolmentSync\Csv;

use EnrolmentSync\Exception\CsvFormatException;
use EnrolmentSync\Exception\FileException;
use EnrolmentSync\Exception\OutputException;

/**
 * One streaming pass over the raw bytes: SHA-256 of the file and its encoding from the BOM.
 * A file with a BOM must be valid in the encoding it names. Without a BOM the file is UTF-8,
 * and RecordReader reads any record that is not valid UTF-8 as Windows-1252.
 *
 * The same pass copies the bytes to a private temporary file, and every later read uses that
 * copy (openCopy). So the hash and both planner passes see exactly the same bytes, even if
 * the original file is changed while the import runs. The copy is a tmpfile(): PHP deletes it
 * when the probe is released or the process ends.
 */
final readonly class FileProbe
{
    private const int CHUNK_BYTES = 65536;

    /**
     * @param resource $copy keeps the temporary copy alive as long as this probe
     */
    private function __construct(
        public string $sha256,
        public Encoding $encoding,
        public int $bomLength,
        private mixed $copy,
    ) {
    }

    /**
     * @throws FileException when the file cannot be read or is empty
     * @throws CsvFormatException when a BOM promises an encoding the bytes do not have
     * @throws OutputException when the temporary copy cannot be written
     *
     * @param ?string $name what messages call the file (default: its path). The HTTP API and MCP
     *     server pass the uploaded file's name or the path relative to the root, so a message never
     *     shows where the server keeps the file.
     */
    public static function of(string $path, ?string $name = null): self
    {
        $name ??= $path;
        $handle = self::openForReading($path, $name);
        $copy = tmpfile();
        if ($copy === false) {
            throw new OutputException('Cannot create a temporary copy of the file.');
        }
        $hash = hash_init('sha256');
        $encoding = null;
        $bomLength = 0;
        $validUtf8 = true;
        $carry = '';
        $size = 0;
        $utf16 = null;

        while (($chunk = self::read($handle, $name)) !== '') {
            hash_update($hash, $chunk);
            if (@fwrite($copy, $chunk) !== strlen($chunk)) {
                throw new OutputException('Cannot write the temporary copy of the file (is the disk full?).');
            }
            if ($size === 0) {
                [$encoding, $bomLength] = self::bom($chunk);
                if ($encoding === null && self::looksLikeUtf16($chunk)) {
                    throw new CsvFormatException(
                        'The file looks like UTF-16 without a byte order mark (every other byte at its start is a'
                        . ' NUL byte). Save it as UTF-8, or as UTF-16 with a byte order mark, and import it again.',
                    );
                }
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
            // Only a UTF-8 BOM promises valid UTF-8; without a BOM, records are checked one by one.
            if ($encoding === Encoding::Utf8 && $validUtf8) {
                [$validUtf8, $carry] = self::checkUtf8($carry . $chunk);
            }
        }
        fclose($handle);

        if ($size === 0) {
            throw new FileException(sprintf('File "%s" is empty.', $name));
        }
        $validUtf8 = $validUtf8 && $carry === '';
        if ($encoding === Encoding::Utf8 && !$validUtf8) {
            throw new CsvFormatException('The file starts with a UTF-8 byte order mark but is not valid UTF-8.');
        }
        $utf16?->finish();

        return new self(
            hash_final($hash),
            $encoding ?? Encoding::Utf8,
            $bomLength,
            $copy,
        );
    }

    /**
     * A new read stream over the private copy, positioned at the start (BOM included).
     *
     * @return resource
     */
    public function openCopy()
    {
        $stream = fopen($this->copyPath(), 'rb');
        if ($stream === false) {
            throw new OutputException('Cannot reopen the temporary copy of the file.');
        }

        return $stream;
    }

    public function copyPath(): string
    {
        return stream_get_meta_data($this->copy)['uri'] ?? '';
    }

    /**
     * @param ?string $name what messages call the file (default: its path)
     * @return resource
     */
    public static function openForReading(string $path, ?string $name = null)
    {
        $name ??= $path;
        if (is_dir($path)) {
            throw new FileException(sprintf('"%s" is a directory, not a file.', $name));
        }
        if (!file_exists($path)) {
            throw new FileException(sprintf('File "%s" does not exist.', $name));
        }
        if (!is_file($path)) {
            throw new FileException(sprintf('"%s" is not a regular file.', $name));
        }
        $handle = is_readable($path) ? @fopen($path, 'rb') : false;
        if ($handle === false) {
            throw new FileException(sprintf('File "%s" is not readable.', $name));
        }

        return $handle;
    }

    /**
     * The next chunk, or '' at the end of the file. A failed read is an error, not the end.
     *
     * @param resource $handle
     * @throws FileException
     */
    private static function read($handle, string $name): string
    {
        error_clear_last();
        $chunk = @fread($handle, self::CHUNK_BYTES);
        if ($chunk === false || error_get_last() !== null) {
            throw new FileException(sprintf('File "%s" could not be read to the end.', $name));
        }

        return $chunk;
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
     * UTF-16 text without a BOM: its first characters (the header, so ASCII) alternate with NUL
     * bytes, "e\0m\0" (little endian) or "\0e\0m" (big endian). No CSV starts with NUL bytes.
     */
    private static function looksLikeUtf16(string $start): bool
    {
        return preg_match('/\A(?:[^\x00]\x00){4}|\A(?:\x00[^\x00]){4}/', $start) === 1;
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
