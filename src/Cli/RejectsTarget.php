<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use EnrolmentSync\Exception\OutputException;
use EnrolmentSync\Report\Output;

/**
 * The --rejects file, opened before the import runs so an unwritable path is an argument error
 * (exit 2) instead of a failure after the database has changed.
 *
 * It is opened without truncating; its old content is only replaced once the import succeeded.
 * If the import fails, a file that this command created is removed again.
 */
final class RejectsTarget
{
    /**
     * @param resource $stream
     */
    private function __construct(
        private $stream,
        private readonly string $path,
        private readonly bool $created,
    ) {
    }

    /**
     * @throws UsageException when the path cannot be opened for writing
     */
    public static function open(string $path): self
    {
        $existed = file_exists($path);
        $stream = is_dir($path) ? false : @fopen($path, 'cb');
        if ($stream === false) {
            throw new UsageException(sprintf('Cannot write the rejects file "%s".', $path));
        }

        return new self($stream, $path, !$existed);
    }

    /**
     * @param resource $spool the finished rejects CSV
     * @throws OutputException
     */
    public function replaceWith($spool): void
    {
        try {
            if (!@ftruncate($this->stream, 0)) {
                throw new OutputException(sprintf('Cannot write the rejects file "%s".', $this->path));
            }
            Output::copy($spool, $this->stream);
        } finally {
            fclose($this->stream);
        }
    }

    /** The import failed: leave no new, empty rejects file behind. */
    public function discard(): void
    {
        fclose($this->stream);
        if ($this->created) {
            @unlink($this->path);
        }
    }
}
