<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Mcp;

use EnrolmentSync\Exception\ConfigurationException;
use EnrolmentSync\Exception\FileException;
use EnrolmentSync\Mcp\FileRoot;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * MCP file access stays inside MCP_FILE_ROOT, whatever path the client sends.
 *
 *     <base>/outside.csv
 *     <base>/root/inside.csv
 *     <base>/root/dir/
 *     <base>/root/link-in  -> inside.csv
 *     <base>/root/link-out -> ../outside.csv
 */
final class FileRootTest extends TestCase
{
    private string $base;
    private FileRoot $root;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/enrolment-sync-root-' . bin2hex(random_bytes(6));
        mkdir($this->base . '/root/dir', 0777, true);
        file_put_contents($this->base . '/outside.csv', 'x');
        file_put_contents($this->base . '/root/inside.csv', 'x');
        symlink($this->base . '/root/inside.csv', $this->base . '/root/link-in');
        symlink($this->base . '/outside.csv', $this->base . '/root/link-out');
        $this->root = FileRoot::at($this->base . '/root');
    }

    protected function tearDown(): void
    {
        foreach (['root/link-in', 'root/link-out', 'root/inside.csv', 'outside.csv'] as $file) {
            unlink($this->base . '/' . $file);
        }
        rmdir($this->base . '/root/dir');
        rmdir($this->base . '/root');
        rmdir($this->base);
    }

    public function testRelativeAbsoluteAndSymlinkedPathsInsideTheRootResolveToTheRealFile(): void
    {
        $real = (string) realpath($this->base . '/root/inside.csv');

        self::assertSame($real, $this->root->resolve('inside.csv'));
        self::assertSame($real, $this->root->resolve('dir/../inside.csv'));
        self::assertSame($real, $this->root->resolve($this->base . '/root/inside.csv'));
        self::assertSame($real, $this->root->resolve('link-in'));
        self::assertSame('inside.csv', $this->root->relative($real));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedPaths(): iterable
    {
        yield 'dot-dot traversal' => ['../outside.csv', 'outside the directory'];
        yield 'absolute path outside' => ['{base}/outside.csv', 'outside the directory'];
        yield 'symlink leading outside' => ['link-out', 'outside the directory'];
        yield 'missing file' => ['nope.csv', 'does not exist'];
        yield 'directory' => ['dir', 'not a readable file'];
        yield 'the root itself' => ['.', 'not a readable file'];
        yield 'empty path' => ['', 'not a readable file'];
        yield 'NUL byte' => ["inside.csv\0.txt", 'NUL byte'];
    }

    #[DataProvider('refusedPaths')]
    public function testPathsThatAreNotAReadableFileInsideTheRootAreRefused(string $path, string $message): void
    {
        $this->expectException(FileException::class);
        $this->expectExceptionMessage($message);

        $this->root->resolve(str_replace('{base}', $this->base, $path));
    }

    public function testTheRootMustBeAnExistingDirectory(): void
    {
        $this->expectException(ConfigurationException::class);

        FileRoot::at($this->base . '/root/inside.csv');
    }
}
