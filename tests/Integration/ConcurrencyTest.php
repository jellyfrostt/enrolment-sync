<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Tests\Support\CliResult;
use EnrolmentSync\Tests\Support\CsvBuilder;
use EnrolmentSync\Tests\Support\IntegrationTestCase;

/**
 * Two `php bin/sync import` processes started together must leave the state of one serial
 * order of the two imports: the advisory lock serialises them, and the loser either waits or
 * gets a clean "another import is running" (exit 5).
 *
 * The two files overlap only partly, and each removes what the other added, so the order
 * matters: A then B leaves B's enrolments, B then A leaves A's. Without the lock both would
 * plan against the same starting state and the result would be a mix of the two.
 */
final class ConcurrencyTest extends IntegrationTestCase
{
    private const int PEOPLE = 6000;

    private string $fileA;
    private string $fileB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fileA = $this->temporaryFile(self::csv(0, 'active', 'Aroha'));
        $this->fileB = $this->temporaryFile(self::csv(intdiv(self::PEOPLE, 2), 'suspended', 'Bea'));
    }

    public function testConcurrentImportsThatWaitEndInTheStateOfOneSerialOrder(): void
    {
        $serialOutcomes = [
            'A then B' => $this->serialState($this->fileA, $this->fileB),
            'B then A' => $this->serialState($this->fileB, $this->fileA),
        ];
        self::assertNotEquals($serialOutcomes['A then B'], $serialOutcomes['B then A'], 'the order matters');

        $results = $this->runTogether(['IMPORT_LOCK_TIMEOUT' => '60']);

        foreach ($results as $result) {
            self::assertSame(0, $result->exitCode, $result->stderr);
        }
        self::assertContains($this->storedData(), $serialOutcomes);
        self::assertSame(2, $this->intScalar('SELECT revision FROM sync_state'));
    }

    public function testConcurrentImportsWithoutWaitingEndInTheStateOfOneSerialOrder(): void
    {
        $outcomes = [
            'A then B' => $this->serialState($this->fileA, $this->fileB),
            'B then A' => $this->serialState($this->fileB, $this->fileA),
            'only A (B was refused)' => $this->serialState($this->fileA),
            'only B (A was refused)' => $this->serialState($this->fileB),
        ];

        $results = $this->runTogether(['IMPORT_LOCK_TIMEOUT' => '0']);

        $exitCodes = array_map(static fn (CliResult $result): int => $result->exitCode, $results);
        sort($exitCodes);
        self::assertContains($exitCodes, [[0, 0], [0, 5]], $results[0]->stderr . $results[1]->stderr);
        foreach ($results as $result) {
            self::assertSame(
                $result->exitCode === 5 ? "error: Another import is running. Try again when it has finished.\n" : '',
                $result->stderr,
            );
        }
        $expected = match (true) {
            $exitCodes === [0, 0] => [$outcomes['A then B'], $outcomes['B then A']],
            $results[0]->exitCode === 0 => [$outcomes['only A (B was refused)']],
            default => [$outcomes['only B (A was refused)']],
        };
        self::assertContains($this->storedData(), $expected);
    }

    /**
     * @param array<string, string> $env
     * @return array{CliResult, CliResult} results of A and B
     */
    private function runTogether(array $env): array
    {
        // With the schema in place the race is about the data, not about creating tables.
        $this->createSchema();
        $a = self::startCli(['import', '--file', $this->fileA], $env);
        $b = self::startCli(['import', '--file', $this->fileB], $env);

        return [$a->wait(), $b->wait()];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function serialState(string ...$files): array
    {
        foreach ($files as $file) {
            $result = self::runCli(['import', '--file', $file]);
            self::assertSame(0, $result->exitCode, $result->stderr);
        }
        $state = $this->storedData();
        $this->dropTables();

        return $state;
    }

    private static function csv(int $firstPerson, string $status, string $firstName): string
    {
        $rows = [];
        for ($person = $firstPerson; $person < $firstPerson + self::PEOPLE; $person++) {
            $rows[] = ['email' => "p$person@example.com", 'status' => $status, 'first_name' => $firstName];
        }

        return CsvBuilder::csv($rows);
    }
}
