<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Tests\Support\IntegrationTestCase;

/**
 * Two `php bin/sync import` processes started together must leave exactly the state of one
 * serial run: the advisory lock serialises them, and the loser either waits or gets a clean
 * "another import is running" (exit 5).
 */
final class ConcurrencyTest extends IntegrationTestCase
{
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = $this->temporaryFile('');
        $generator = dirname(__DIR__) . '/bin/generate-csv.php';
        exec(sprintf(
            '%s %s --rows=10000 --messy --seed=7 --out=%s',
            PHP_BINARY,
            escapeshellarg($generator),
            escapeshellarg($this->file),
        ));
    }

    public function testConcurrentImportsWithoutWaitingEndLikeASerialRun(): void
    {
        $expected = $this->serialRunState();

        $first = self::startCli(['import', '--file', $this->file], ['IMPORT_LOCK_TIMEOUT' => '0']);
        $second = self::startCli(['import', '--file', $this->file], ['IMPORT_LOCK_TIMEOUT' => '0']);
        $results = [$first->wait(), $second->wait()];

        $exitCodes = array_map(static fn ($result): int => $result->exitCode, $results);
        sort($exitCodes);
        self::assertContains($exitCodes, [[0, 0], [0, 5]], $results[0]->stderr . $results[1]->stderr);
        foreach ($results as $result) {
            self::assertSame(
                $result->exitCode === 5 ? "error: Another import is running. Try again when it has finished.\n" : '',
                $result->stderr,
            );
        }
        self::assertSame($expected, $this->storedData());
    }

    public function testConcurrentImportsThatWaitBothSucceed(): void
    {
        $expected = $this->serialRunState();

        $first = self::startCli(['import', '--file', $this->file, '--format=json']);
        $second = self::startCli(['import', '--file', $this->file, '--format=json']);
        $results = [$first->wait(), $second->wait()];

        foreach ($results as $result) {
            self::assertSame(0, $result->exitCode, $result->stderr);
        }
        $unchanged = array_map(
            static fn ($result): bool => !str_contains($result->stdout, '"action":"create"'),
            $results,
        );
        sort($unchanged);
        self::assertSame([false, true], $unchanged, 'one run created everything, the other found it unchanged');
        self::assertSame($expected, $this->storedData());
        self::assertSame(1, $this->intScalar('SELECT revision FROM sync_state'));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function serialRunState(): array
    {
        $result = self::runCli(['import', '--file', $this->file]);
        self::assertSame(0, $result->exitCode, $result->stderr);
        $state = $this->storedData();
        $this->dropTables();

        return $state;
    }
}
