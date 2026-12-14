<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Domain\Action;
use EnrolmentSync\Domain\Reason;

/**
 * Number of rows per action and per reason. Every action and reason is always present.
 * Also counts the rows that were read as Windows-1252 and the rows whose source_updated_at is
 * beyond MAX_FUTURE_SKEW (neither is part of toArray()).
 */
final class Counts
{
    /** @var array<string, int> */
    private array $actions;

    /** @var array<string, int> */
    private array $reasons;

    private int $windows1252Rows = 0;

    private int $futureTimestampRows = 0;

    public function __construct()
    {
        $this->actions = array_fill_keys(array_column(Action::cases(), 'value'), 0);
        $this->reasons = array_fill_keys(array_column(Reason::cases(), 'value'), 0);
    }

    public function add(Action $action, Reason $reason): void
    {
        $this->actions[$action->value]++;
        $this->reasons[$reason->value]++;
    }

    public function addWindows1252Row(): void
    {
        $this->windows1252Rows++;
    }

    public function windows1252Rows(): int
    {
        return $this->windows1252Rows;
    }

    public function addFutureTimestampRow(): void
    {
        $this->futureTimestampRows++;
    }

    public function futureTimestampRows(): int
    {
        return $this->futureTimestampRows;
    }

    public function action(Action $action): int
    {
        return $this->actions[$action->value];
    }

    public function total(): int
    {
        return array_sum($this->actions);
    }

    /**
     * @return array{actions: array<string, int>, reasons: array<string, int>}
     */
    public function toArray(): array
    {
        return ['actions' => $this->actions, 'reasons' => $this->reasons];
    }
}
