<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

use PHPUnit\Framework\Attributes\After;

/**
 * Writes byte-exact test files to the system temp directory and removes them after each test.
 */
trait TemporaryFiles
{
    /** @var list<string> */
    private array $temporaryFiles = [];

    protected function temporaryFile(string $bytes, string $suffix = '.csv'): string
    {
        $path = sys_get_temp_dir() . '/enrolment-sync-' . bin2hex(random_bytes(6)) . $suffix;
        file_put_contents($path, $bytes);
        $this->temporaryFiles[] = $path;

        return $path;
    }

    #[After]
    protected function removeTemporaryFiles(): void
    {
        foreach ($this->temporaryFiles as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        $this->temporaryFiles = [];
    }
}
