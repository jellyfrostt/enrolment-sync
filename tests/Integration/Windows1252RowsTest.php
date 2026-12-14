<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Import\Origin;
use EnrolmentSync\Tests\Support\CollectingSink;
use EnrolmentSync\Tests\Support\CsvBuilder;
use EnrolmentSync\Tests\Support\IntegrationTestCase;

/**
 * Rows that are not valid UTF-8 are read as Windows-1252 one by one, and the preview says how
 * many, so the fallback is never silent.
 */
final class Windows1252RowsTest extends IntegrationTestCase
{
    public function testThePreviewCountsRowsReadAsWindows1252(): void
    {
        $csv = CsvBuilder::csv([
            ['email' => 'jose@example.com', 'first_name' => 'José'],
            ['email' => 'zoe@example.com', 'first_name' => "Zo\xEB", 'last_name' => "O\x92Brien"],
            ['email' => 'ana@example.com'],
        ]);
        $sink = new CollectingSink();

        $summary = $this->service()->preview($this->temporaryFile($csv), 'mixed.csv', Origin::Cli, $sink, $sink);

        self::assertSame(1, $summary->windows1252Rows);
        self::assertSame([false, true, false], array_map(
            static fn ($row): bool => $row->decodedAsWindows1252,
            $sink->rows,
        ));
        self::assertSame(['1 create ok', '2 create ok', '3 create ok'], $sink->summary());
        $zoe = $sink->rows[1]->changes;
        self::assertContains('Zoë', array_column(array_map(static fn ($c): array => $c->toArray(), $zoe), 'to'));
        self::assertContains('O’Brien', array_column(array_map(static fn ($c): array => $c->toArray(), $zoe), 'to'));
    }
}
