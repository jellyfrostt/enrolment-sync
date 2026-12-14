<?php

declare(strict_types=1);

namespace EnrolmentSync\Report;

use EnrolmentSync\Domain\Action;
use EnrolmentSync\Import\Change;
use EnrolmentSync\Import\Counts;
use EnrolmentSync\Import\PlannedRow;
use EnrolmentSync\Import\Removal;
use EnrolmentSync\Import\RemovalSink;
use EnrolmentSync\Import\RowSink;

/**
 * The CLI's human-readable report: summary, then every row that is not create/unchanged,
 * then the removals. The summary is only known at the end, so rows and removals are
 * spooled to temporary streams (memory first, disk when large) and copied after it.
 */
final class TextReportWriter implements RowSink, RemovalSink
{
    /** @var resource */
    private $rows;

    /** @var resource */
    private $removals;

    /**
     * @param resource $stream
     */
    public function __construct(private $stream)
    {
        $this->rows = self::spool();
        $this->removals = self::spool();
    }

    public function accept(PlannedRow|Removal $item): void
    {
        if ($item instanceof Removal) {
            fwrite($this->removals, sprintf("  %s  %s  (%s)\n", $item->email, $item->courseCode, $item->role));

            return;
        }
        if ($item->action === Action::Create || $item->action === Action::Unchanged) {
            return;
        }
        $detail = $item->message ?? implode('; ', array_map(
            static fn (Change $c): string
                => sprintf('%s: %s -> %s', $c->field, $c->from ?? '(none)', $c->to ?? '(none)'),
            $item->changes,
        ));
        fwrite($this->rows, sprintf(
            "  line %d (file line %d): %s %s: %s\n",
            $item->line,
            $item->physicalLine,
            $item->action->value,
            $item->reason->value,
            $detail,
        ));
    }

    public function finish(string $title, Counts $counts, int $removals): void
    {
        $summary = $counts->toArray();

        fwrite($this->stream, $title . "\n");
        fwrite($this->stream, sprintf("Rows: %d\n", $counts->total()));
        fwrite($this->stream, sprintf("Actions: %s\n", self::nonZero($summary['actions'])));
        fwrite($this->stream, sprintf("Reasons: %s\n", self::nonZero($summary['reasons'])));
        fwrite($this->stream, sprintf("Removals: %d\n", $removals));
        self::section($this->stream, 'Rows to review (update, skip, conflict):', $this->rows);
        self::section($this->stream, 'Removals (stored enrolments not in the file):', $this->removals);
    }

    /**
     * "create 32, skip 2", leaving out zero counts.
     *
     * @param array<string, int> $numbers
     */
    private static function nonZero(array $numbers): string
    {
        $parts = [];
        foreach ($numbers as $name => $count) {
            if ($count > 0) {
                $parts[] = $name . ' ' . $count;
            }
        }

        return $parts === [] ? 'none' : implode(', ', $parts);
    }

    /**
     * @param resource $out
     * @param resource $spool
     */
    private static function section($out, string $heading, $spool): void
    {
        if (ftell($spool) === 0) {
            return;
        }
        fwrite($out, "\n" . $heading . "\n");
        rewind($spool);
        stream_copy_to_stream($spool, $out);
        fclose($spool);
    }

    /**
     * @return resource
     */
    private static function spool()
    {
        $stream = fopen('php://temp/maxmemory:1048576', 'w+b');
        assert($stream !== false);

        return $stream;
    }
}
