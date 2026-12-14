<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Domain\Action;
use EnrolmentSync\Domain\Reason;

/**
 * The classification of one data row, as streamed to a RowSink in file order.
 */
final readonly class PlannedRow
{
    /**
     * @param list<Change> $changes for create: every field with from = null
     * @param list<string> $rawHeader the file's header as written
     * @param list<string> $rawValues the row's values as written (for rejects.csv)
     * @param bool $decodedAsWindows1252 the record was not valid UTF-8 and was read as Windows-1252
     * @param bool $futureSourceUpdatedAt source_updated_at is beyond MAX_FUTURE_SKEW; the message warns about it
     */
    public function __construct(
        public int $line,
        public int $physicalLine,
        public Action $action,
        public Reason $reason,
        public ?string $message,
        public ?string $email,
        public ?string $courseCode,
        public ?string $role,
        public array $changes,
        public array $rawHeader,
        public array $rawValues,
        public bool $decodedAsWindows1252 = false,
        public bool $futureSourceUpdatedAt = false,
    ) {
    }

    /**
     * The API's PreviewRow shape (ARCHITECTURE §9).
     *
     * @return array{
     *     line: int, physical_line: int, action: string, reason: string, message: ?string,
     *     email: ?string, course_code: ?string, role: ?string,
     *     changes: list<array{field: string, from: ?string, to: ?string}>
     * }
     */
    public function toArray(): array
    {
        return [
            'line' => $this->line,
            'physical_line' => $this->physicalLine,
            'action' => $this->action->value,
            'reason' => $this->reason->value,
            'message' => $this->message,
            'email' => $this->email,
            'course_code' => $this->courseCode,
            'role' => $this->role,
            'changes' => array_map(static fn (Change $change): array => $change->toArray(), $this->changes),
        ];
    }
}
