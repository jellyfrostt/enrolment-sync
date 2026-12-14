<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * One field an import would change. Timestamps are UTC ISO-8601 strings.
 */
final readonly class Change
{
    public function __construct(
        public string $field,
        public ?string $from,
        public ?string $to,
    ) {
    }

    /**
     * @return array{field: string, from: ?string, to: ?string}
     */
    public function toArray(): array
    {
        return ['field' => $this->field, 'from' => $this->from, 'to' => $this->to];
    }
}
