<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Domain\Action;
use EnrolmentSync\Domain\Reason;

/**
 * Number of rows per action and per reason. Every action and reason is always present.
 */
final class Counts
{
    /** @var array<string, int> */
    private array $actions;

    /** @var array<string, int> */
    private array $reasons;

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

    public function action(Action $action): int
    {
        return $this->actions[$action->value];
    }

    public function reason(Reason $reason): int
    {
        return $this->reasons[$reason->value];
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
