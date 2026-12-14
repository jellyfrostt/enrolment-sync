<?php

declare(strict_types=1);

namespace EnrolmentSync\Report;

use EnrolmentSync\Exception\OutputException;

/**
 * Checked writes for reports and spools. fwrite returns false or a short count when the disk
 * is full or the reader went away; ignoring that would leave a silently truncated report.
 */
final class Output
{
    /**
     * @param resource $stream
     * @throws OutputException
     */
    public static function write($stream, string $bytes): void
    {
        if ($bytes !== '' && @fwrite($stream, $bytes) !== strlen($bytes)) {
            throw new OutputException('Could not write the report (is the disk full?).');
        }
    }

    /**
     * Copies everything in $from, from its start, to $to.
     *
     * @param resource $from
     * @param resource $to
     * @throws OutputException
     */
    public static function copy($from, $to): void
    {
        rewind($from);
        $size = fstat($from)['size'] ?? null;
        $copied = @stream_copy_to_stream($from, $to);
        if ($copied === false || $copied !== $size) {
            throw new OutputException('Could not write the report (is the disk full?).');
        }
    }

    /**
     * A temporary stream that stays in memory up to $maxMemoryBytes and then moves to disk.
     *
     * @return resource
     * @throws OutputException
     */
    public static function spool(int $maxMemoryBytes)
    {
        $stream = fopen('php://temp/maxmemory:' . $maxMemoryBytes, 'w+b');
        if ($stream === false) {
            throw new OutputException('Could not create a temporary file for the report.');
        }

        return $stream;
    }
}
