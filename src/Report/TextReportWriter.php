<?php

declare(strict_types=1);

namespace EnrolmentSync\Report;

use EnrolmentSync\Domain\Action;
use EnrolmentSync\Exception\SyncException;
use EnrolmentSync\Import\Change;
use EnrolmentSync\Import\Counts;
use EnrolmentSync\Import\PlannedRow;
use EnrolmentSync\Import\Removal;
use EnrolmentSync\Import\RemovalSink;
use EnrolmentSync\Import\RowSink;

/**
 * The CLI's human-readable report: summary (with warnings when rows were read as Windows-1252
 * or have a source_updated_at far in the future, and first of all the error apply would fail
 * with, if any), then every row that is not create/unchanged or that carries a warning, then
 * the removals. The summary
 * is only known at the end, so rows and removals are spooled to temporary streams (memory
 * first, disk when large) and copied after it.
 */
final class TextReportWriter implements RowSink, RemovalSink
{
    private const int SPOOL_MEMORY_BYTES = 1_048_576;

    /** How many line numbers a warning lists. */
    private const int LISTED_LINES = 10;

    private int $windows1252Rows = 0;

    /** @var list<int> the first LISTED_LINES of them */
    private array $windows1252Lines = [];

    private int $futureTimestampRows = 0;

    /** @var list<int> the first LISTED_LINES of them */
    private array $futureTimestampLines = [];

    /** @var resource */
    private $rows;

    /** @var resource */
    private $removals;

    /**
     * @param resource $stream
     */
    public function __construct(private $stream)
    {
        $this->rows = Output::spool(self::SPOOL_MEMORY_BYTES);
        $this->removals = Output::spool(self::SPOOL_MEMORY_BYTES);
    }

    public function accept(PlannedRow|Removal $item): void
    {
        if ($item instanceof Removal) {
            Output::write($this->removals, sprintf("  %s  %s  (%s)\n", $item->email, $item->courseCode, $item->role));

            return;
        }
        if ($item->decodedAsWindows1252 && ++$this->windows1252Rows <= self::LISTED_LINES) {
            $this->windows1252Lines[] = $item->line;
        }
        if ($item->futureSourceUpdatedAt && ++$this->futureTimestampRows <= self::LISTED_LINES) {
            $this->futureTimestampLines[] = $item->line;
        }
        if (
            ($item->action === Action::Create || $item->action === Action::Unchanged)
            && !$item->futureSourceUpdatedAt
        ) {
            return;
        }
        $detail = $item->action === Action::Update && $item->message !== null
            ? $item->message . '; ' . self::changes($item->changes)
            : $item->message ?? self::changes($item->changes);
        Output::write($this->rows, sprintf(
            "  line %d (file line %d): %s %s: %s\n",
            $item->line,
            $item->physicalLine,
            $item->action->value,
            $item->reason->value,
            $detail,
        ));
    }

    /**
     * @param ?SyncException $applyRefusal the error an apply of this file would fail with (dry run only);
     *     then the removals are listed as what the file leaves out, not as what will be deleted
     */
    public function finish(string $title, Counts $counts, int $removals, ?SyncException $applyRefusal = null): void
    {
        $summary = $counts->toArray();
        $refused = $applyRefusal !== null;

        Output::write($this->stream, $title . "\n"
            . ($refused
                ? sprintf("Apply would be refused (%s): %s\n", $applyRefusal->errorCode(), $applyRefusal->getMessage())
                : '')
            . sprintf("Rows: %d\n", $counts->total())
            . sprintf("Actions: %s\n", self::nonZero($summary['actions']))
            . sprintf("Reasons: %s\n", self::nonZero($summary['reasons']))
            . sprintf(
                "Removals: %d%s\n",
                $removals,
                $refused && $removals > 0 ? ' (none would happen, because apply would be refused)' : '',
            )
            . $this->windows1252Warning()
            . $this->futureTimestampWarning());
        self::section($this->stream, 'Rows to review (update, skip, conflict, or with a warning):', $this->rows);
        self::section(
            $this->stream,
            $refused
                ? 'Stored enrolments not in the file (not removed, because apply would be refused):'
                : 'Removals (stored enrolments not in the file):',
            $this->removals,
        );
    }

    /** "Warning: 2 rows were not valid UTF-8 and were read as Windows-1252: lines 4, 9", or nothing. */
    private function windows1252Warning(): string
    {
        if ($this->windows1252Rows === 0) {
            return '';
        }
        $one = $this->windows1252Rows === 1;

        return sprintf(
            "Warning: %d %s not valid UTF-8 and %s read as Windows-1252: %s\n",
            $this->windows1252Rows,
            $one ? 'row was' : 'rows were',
            $one ? 'was' : 'were',
            self::lines($this->windows1252Rows, $this->windows1252Lines),
        );
    }

    /** "Warning: 2 rows have a source_updated_at further in the future than ...: lines 3, 7", or nothing. */
    private function futureTimestampWarning(): string
    {
        if ($this->futureTimestampRows === 0) {
            return '';
        }
        $one = $this->futureTimestampRows === 1;

        return sprintf(
            "Warning: %d %s a source_updated_at further in the future than MAX_FUTURE_SKEW and %s classified"
            . " as usual: %s\n",
            $this->futureTimestampRows,
            $one ? 'row has' : 'rows have',
            $one ? 'was' : 'were',
            self::lines($this->futureTimestampRows, $this->futureTimestampLines),
        );
    }

    /**
     * "line 4", "lines 4, 9", or the first LISTED_LINES followed by "…".
     *
     * @param list<int> $listed
     */
    private static function lines(int $total, array $listed): string
    {
        return sprintf(
            '%s %s%s',
            $total === 1 ? 'line' : 'lines',
            implode(', ', $listed),
            $total > self::LISTED_LINES ? ', …' : '',
        );
    }

    /**
     * "status: active -> suspended; ..."
     *
     * @param list<Change> $changes
     */
    private static function changes(array $changes): string
    {
        return implode('; ', array_map(
            static fn (Change $c): string
                => sprintf('%s: %s -> %s', $c->field, $c->from ?? '(none)', $c->to ?? '(none)'),
            $changes,
        ));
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
        Output::write($out, "\n" . $heading . "\n");
        Output::copy($spool, $out);
        fclose($spool);
    }
}
