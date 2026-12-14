<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Import\Origin;
use EnrolmentSync\Report\JsonRowsWriter;
use EnrolmentSync\Tests\Support\CollectingSink;
use EnrolmentSync\Tests\Support\CsvBuilder;
use EnrolmentSync\Tests\Support\IntegrationTestCase;

/**
 * A source_updated_at far in the future is a warning, not a rejection: the classification, and so
 * the CLI's JSON, must not depend on the day the import runs.
 */
final class FutureTimestampTest extends IntegrationTestCase
{
    private const string FUTURE_WARNING = 'source_updated_at "2027-03-01T08:00:00" is more than 24 hours in the'
        . ' future (latest expected: 2026-12-15T00:00:00Z); later corrections with earlier timestamps would be'
        . ' skipped as stale_source';

    public function testAFarFutureSourceUpdatedAtIsCreatedWithAWarning(): void
    {
        $sink = $this->preview(CsvBuilder::csv([
            ['email' => 'future@example.com', 'source_updated_at' => '2027-03-01T08:00:00'],
            ['email' => 'today@example.com'],
        ]));

        self::assertSame(['1 create ok', '2 create ok'], $sink->summary());
        self::assertSame(self::FUTURE_WARNING, $sink->rows[0]->message);
        self::assertTrue($sink->rows[0]->futureSourceUpdatedAt);
        self::assertNull($sink->rows[1]->message);
        self::assertFalse($sink->rows[1]->futureSourceUpdatedAt);
    }

    public function testTheWarningIsAddedToTheRowsOwnMessage(): void
    {
        $sink = $this->preview(CsvBuilder::csv([
            ['email' => 'future@example.com'],
            ['email' => 'future@example.com', 'source_updated_at' => '2027-03-01T08:00:00'],
        ]));

        self::assertSame(['1 create ok', '2 skip duplicate_in_file'], $sink->summary());
        self::assertSame(
            'duplicate of line 1 (same email, course and role); the first occurrence wins; ' . self::FUTURE_WARNING,
            $sink->rows[1]->message,
        );
    }

    public function testThePreviewCountsRowsWithAFutureSourceUpdatedAt(): void
    {
        $file = $this->temporaryFile(CsvBuilder::csv([
            ['email' => 'a@example.com', 'source_updated_at' => '2027-03-01T08:00:00'],
            ['email' => 'b@example.com', 'source_updated_at' => '2099-12-31T23:00:00'],
            ['email' => 'c@example.com'],
        ]));

        $summary = $this->service()->preview($file, 'x.csv', Origin::Cli, new CollectingSink());

        self::assertSame(2, $summary->futureTimestampRows);
        self::assertSame(2, $summary->toArray()['future_timestamp_rows']);
    }

    public function testTheClassificationIsTheSameWhateverTheDateOfTheImport(): void
    {
        $file = $this->temporaryFile(CsvBuilder::csv([
            ['email' => 'a@example.com', 'source_updated_at' => '2027-03-01T08:00:00'],
            ['email' => 'b@example.com', 'source_updated_at' => '2099-12-31T23:00:00'],
            ['email' => 'c@example.com', 'source_updated_at' => '2100-01-02T00:00:00'], // outside 1970-2100
            ['email' => 'a@example.com', 'source_updated_at' => '2026-01-01T08:00:00'],
        ]));

        $today = $this->jsonRows($file);
        $this->clock->advance('+3 years');
        $later = $this->jsonRows($file);

        self::assertSame(
            '{"rows":[{"line":1,"action":"create","reason":"ok"},{"line":2,"action":"create","reason":"ok"},'
            . '{"line":3,"action":"skip","reason":"bad_date"},{"line":4,"action":"skip","reason":"stale_source"}]}'
            . "\n",
            $today,
        );
        self::assertSame($today, $later);
    }

    private function jsonRows(string $file): string
    {
        $stream = fopen('php://memory', 'w+b');
        self::assertIsResource($stream);
        $writer = new JsonRowsWriter($stream);
        $this->service()->preview($file, 'x.csv', Origin::Cli, $writer);
        $writer->finish();
        rewind($stream);

        return (string) stream_get_contents($stream);
    }
}
