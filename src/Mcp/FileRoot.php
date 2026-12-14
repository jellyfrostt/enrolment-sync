<?php

declare(strict_types=1);

namespace EnrolmentSync\Mcp;

use EnrolmentSync\Exception\ConfigurationException;
use EnrolmentSync\Exception\FileException;

/**
 * The only directory the MCP tools may read from (MCP_FILE_ROOT). A file path is resolved to
 * its real path first, so ".." segments and symlinks cannot lead outside the root.
 */
final readonly class FileRoot
{
    private function __construct(public string $path)
    {
    }

    /**
     * @throws ConfigurationException when the directory does not exist
     */
    public static function at(string $directory): self
    {
        $real = realpath($directory);
        if ($real === false || !is_dir($real)) {
            throw new ConfigurationException(sprintf('MCP_FILE_ROOT "%s" is not a directory.', $directory));
        }

        return new self($real);
    }

    /**
     * @return string the real path of a readable regular file inside the root
     * @throws FileException
     */
    public function resolve(string $filePath): string
    {
        if (str_contains($filePath, "\0")) {
            throw new FileException('The file path contains a NUL byte.');
        }
        $real = realpath(self::isAbsolute($filePath) ? $filePath : $this->path . DIRECTORY_SEPARATOR . $filePath);
        if ($real === false) {
            throw new FileException(sprintf('The file "%s" does not exist.', $filePath));
        }
        if ($real !== $this->path && !str_starts_with($real, $this->prefix())) {
            throw new FileException(sprintf(
                'The file "%s" is outside the directory this server may read (MCP_FILE_ROOT).',
                $filePath,
            ));
        }
        if (!is_file($real) || !is_readable($real)) {
            throw new FileException(sprintf('"%s" is not a readable file.', $filePath));
        }

        return $real;
    }

    /** The resolved file's path relative to the root, as recorded in the import run. */
    public function relative(string $realPath): string
    {
        return substr($realPath, strlen($this->prefix()));
    }

    private function prefix(): string
    {
        return rtrim($this->path, '/\\') . DIRECTORY_SEPARATOR;
    }

    private static function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/') || str_starts_with($path, '\\') || preg_match('/^[A-Za-z]:/', $path) === 1;
    }
}
