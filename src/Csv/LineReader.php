<?php

declare(strict_types=1);

namespace EnrolmentSync\Csv;

use EnrolmentSync\Exception\CsvFormatException;

/**
 * Splits a stream into physical lines. CRLF, LF and a bare CR each end a line, so files with
 * mixed line endings (an LF file with one old Mac CR line) are read line by line. Each line
 * is returned with its own line ending, so line breaks inside quoted fields stay as written.
 *
 * fgets only knows LF, which is why the stream is read in chunks and split here.
 */
final class LineReader
{
    private const int CHUNK_BYTES = 65536;

    private string $buffer = '';

    /** Offset in $buffer where the next line starts. */
    private int $position = 0;

    private bool $atEnd = false;

    private int $linesRead = 0;

    /**
     * @param resource $stream
     * @param int $maxLineBytes how far to buffer while looking for a line ending; without one in
     *                          sight, a piece of this size is returned (and the caller rejects it)
     */
    public function __construct(private $stream, private readonly int $maxLineBytes)
    {
    }

    /** Number of lines returned so far, i.e. the physical line number of the last one. */
    public function linesRead(): int
    {
        return $this->linesRead;
    }

    /**
     * @return string|null the next line including its line ending, or null at the end of the stream
     */
    public function next(): ?string
    {
        while (true) {
            $available = strlen($this->buffer);
            $end = $this->position + strcspn($this->buffer, "\r\n", $this->position);
            $crMayBeFollowedByLf = $end === $available - 1 && $this->buffer[$end] === "\r" && !$this->atEnd;
            if ($end < $available && !$crMayBeFollowedByLf) {
                $crlf = $this->buffer[$end] === "\r" && ($this->buffer[$end + 1] ?? '') === "\n";

                return $this->take($end + ($crlf ? 2 : 1) - $this->position);
            }
            if ($available - $this->position > $this->maxLineBytes) {
                return $this->take($this->maxLineBytes);
            }
            if ($this->atEnd) {
                return $this->position < $available ? $this->take($available - $this->position) : null;
            }
            $this->fill();
        }
    }

    public function close(): void
    {
        fclose($this->stream);
    }

    private function take(int $length): string
    {
        $line = substr($this->buffer, $this->position, $length);
        $this->position += $length;
        $this->linesRead++;

        return $line;
    }

    /**
     * Appends the next chunk of the stream to the unread part of the buffer.
     *
     * A failed read (for example a decoding stream filter that hits invalid bytes) is an error,
     * never the end of the file: taking it for the end would make every later row a removal.
     *
     * @throws CsvFormatException
     */
    private function fill(): void
    {
        error_clear_last();
        $chunk = @fread($this->stream, self::CHUNK_BYTES);
        if ($chunk === false || error_get_last() !== null) {
            throw new CsvFormatException(sprintf(
                'The file could not be read after line %d: it has bytes that are not valid in its encoding.',
                $this->linesRead,
            ));
        }
        if ($chunk === '' && feof($this->stream)) {
            $this->atEnd = true;

            return;
        }
        $this->buffer = substr($this->buffer, $this->position) . $chunk;
        $this->position = 0;
    }
}
