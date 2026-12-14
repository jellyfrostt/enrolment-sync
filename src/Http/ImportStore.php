<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use Closure;
use RuntimeException;

/**
 * Uploaded files and preview results on disk, one directory per import (ARCHITECTURE §9):
 *
 *     <root>/<id>/upload.csv       the API's own copy of the upload; apply reads this
 *     <root>/<id>/rows.ndjson      one PreviewRow per line, in file order
 *     <root>/<id>/removals.ndjson  one removal per line, ordered by email, course_code
 *     <root>/<id>/rejects.csv      skip and conflict rows (ARCHITECTURE §8.1)
 *     <root>/<id>/preview.json     the summary; written last, so its presence means "complete"
 *     <root>/<id>/result.json      the ApplyResult, once applied
 *
 * Every file is written to "<name>.tmp" and renamed into place, so a reader never sees half a file.
 * Ids are 32 lowercase hex characters, checked before any path is built from them.
 */
final readonly class ImportStore
{
    private const string ID_PATTERN = '/^[0-9a-f]{32}$/';

    public function __construct(private string $root)
    {
    }

    /** Creates an empty directory for a new import and returns its id. */
    public function create(): string
    {
        $id = bin2hex(random_bytes(16));
        $dir = $this->root . '/' . $id;
        if (!@mkdir($dir, 0o775, true) && !is_dir($dir)) {
            throw new RuntimeException(sprintf('Cannot create the import directory "%s".', $dir));
        }

        return $id;
    }

    /** True when the id is well-formed and its preview was completely written. */
    public function exists(string $id): bool
    {
        return preg_match(self::ID_PATTERN, $id) === 1 && is_file($this->root . '/' . $id . '/preview.json');
    }

    /**
     * Path of a file of a complete import, for reading.
     *
     * @throws HttpException not_found unless the import exists
     */
    public function path(string $id, string $file): string
    {
        if (!$this->exists($id)) {
            throw HttpException::notFound(sprintf('There is no import "%s".', $id));
        }

        return $this->root . '/' . $id . '/' . $file;
    }

    /** Path of a file of an import that is still being created (no preview.json yet). */
    public function draftPath(string $id, string $file): string
    {
        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            throw HttpException::notFound(sprintf('There is no import "%s".', $id));
        }

        return $this->root . '/' . $id . '/' . $file;
    }

    /**
     * Opens "<file>.tmp" for writing; publish() moves it into place.
     *
     * @return resource
     */
    public function openTemporary(string $id, string $file)
    {
        $stream = fopen($this->draftPath($id, $file) . '.tmp', 'wb');
        if ($stream === false) {
            throw new RuntimeException(sprintf('Cannot write "%s" for import %s.', $file, $id));
        }

        return $stream;
    }

    public function publish(string $id, string $file): void
    {
        $path = $this->draftPath($id, $file);
        if (!rename($path . '.tmp', $path)) {
            throw new RuntimeException(sprintf('Cannot move "%s" into place for import %s.', $file, $id));
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public function writeJson(string $id, string $file, array $data): void
    {
        $stream = $this->openTemporary($id, $file);
        fwrite($stream, json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        fclose($stream);
        $this->publish($id, $file);
    }

    /**
     * @return array<string, mixed>|null null when the file does not exist
     */
    public function readJson(string $id, string $file): ?array
    {
        $path = $this->path($id, $file);
        if (!is_file($path)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new RuntimeException(sprintf('"%s" of import %s is not a JSON object.', $file, $id));
        }

        /** @var array<string, mixed> */
        return $data;
    }

    /** Removes an import that could not be completed (e.g. the upload was not a valid CSV). */
    public function delete(string $id): void
    {
        $dir = dirname($this->draftPath($id, 'upload.csv'));
        foreach (glob($dir . '/*') ?: [] as $path) {
            unlink($path);
        }
        if (is_dir($dir)) {
            rmdir($dir);
        }
    }

    /**
     * Runs $work while holding an exclusive lock on this import, so two requests for the same
     * import (e.g. two applies) run one after the other. The lock is released when $work ends.
     *
     * @template T
     * @param Closure(): T $work
     * @return T
     */
    public function exclusively(string $id, Closure $work): mixed
    {
        $lock = fopen($this->path($id, 'apply.lock'), 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new RuntimeException(sprintf('Cannot lock import %s.', $id));
        }
        try {
            return $work();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
