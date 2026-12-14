<?php

declare(strict_types=1);

namespace EnrolmentSync\Report;

use EnrolmentSync\Import\PlannedRow;
use EnrolmentSync\Import\Removal;
use EnrolmentSync\Import\RemovalSink;
use EnrolmentSync\Import\RowSink;

/**
 * Passes every row and removal on to several sinks (e.g. the report and rejects.csv).
 */
final class FanOutSink implements RowSink, RemovalSink
{
    /** @var list<RowSink|RemovalSink> */
    private array $sinks;

    public function __construct(RowSink|RemovalSink ...$sinks)
    {
        $this->sinks = array_values($sinks);
    }

    public function accept(PlannedRow|Removal $item): void
    {
        foreach ($this->sinks as $sink) {
            if ($item instanceof PlannedRow && $sink instanceof RowSink) {
                $sink->accept($item);
            } elseif ($item instanceof Removal && $sink instanceof RemovalSink) {
                $sink->accept($item);
            }
        }
    }
}
