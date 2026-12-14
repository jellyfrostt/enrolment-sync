<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Csv\CsvFile;
use EnrolmentSync\Csv\CsvRecord;
use EnrolmentSync\Domain\Action;
use EnrolmentSync\Domain\Reason;
use EnrolmentSync\Domain\Timestamp;
use EnrolmentSync\Validation\Rejection;
use EnrolmentSync\Validation\RowValidator;
use EnrolmentSync\Validation\ValidRow;

/**
 * Pass 2: classifies every row in file order (ARCHITECTURE §4, §5).
 *
 * Rules 1-3 come from the row itself and the InFileIndex. In-file winners are buffered with
 * the rows around them; every CHUNK_SIZE winners the stored state is looked up with one query,
 * rule 4 is applied, the writes are recorded (apply only), and the buffered rows are emitted
 * to the sink in file order. Memory is bounded by the chunk, not the file.
 */
final class Planner
{
    public const int CHUNK_SIZE = 500;
    /** Flush even with fewer winners, so a long run of skipped rows cannot grow the buffer without limit. */
    private const int MAX_BUFFERED_ROWS = 2000;

    /**
     * @param RowValidator $validator the same validator (same "now") that built the InFileIndex
     */
    public function __construct(
        private readonly RowValidator $validator,
        private readonly RowClassifier $classifier = new RowClassifier(),
    ) {
    }

    public function plan(
        CsvFile $file,
        InFileIndex $index,
        StoredState $state,
        ?PlannedWrites $writes,
        RowSink $sink,
    ): Counts {
        $counts = new Counts();
        $buffer = [];
        $winners = 0;

        foreach ($file->records() as $record) {
            $row = $this->validator->validate($record, $file->columns);
            $item = $row instanceof Rejection
                ? $this->row($file, $record, $row, Action::Skip, $row->reason, $row->message())
                : $this->inFileRules($file, $index, $record, $row);
            $buffer[] = $item;
            $winners += $item instanceof PendingWinner ? 1 : 0;

            if ($winners >= self::CHUNK_SIZE || count($buffer) >= self::MAX_BUFFERED_ROWS) {
                $this->flush($buffer, $file, $state, $writes, $sink, $counts);
                $buffer = [];
                $winners = 0;
            }
        }
        $this->flush($buffer, $file, $state, $writes, $sink, $counts);

        return $counts;
    }

    /** Rules 2 and 3: role conflicts, then duplicates of the first valid row. */
    private function inFileRules(
        CsvFile $file,
        InFileIndex $index,
        CsvRecord $record,
        ValidRow $row,
    ): PlannedRow|PendingWinner {
        $roles = $index->conflictingRoles($row->email, $row->courseCode);
        if ($roles !== []) {
            $firstLines = [];
            foreach ($roles as $role => $line) {
                $firstLines[] = sprintf('%s (line %d)', $role, $line);
            }

            return $this->row($file, $record, $row, Action::Conflict, Reason::RoleConflictInFile, sprintf(
                'same email and course appear with different roles in this file: %s',
                implode(', ', $firstLines),
            ));
        }
        $firstLine = $index->firstLine($row->email, $row->courseCode);
        if ($firstLine !== $record->line) {
            $winnerUpdatedAt = $index->sourceUpdatedAtOfLine($firstLine);
            if ($row->sourceUpdatedAt < $winnerUpdatedAt) {
                return $this->row($file, $record, $row, Action::Skip, Reason::StaleSource, sprintf(
                    'older than line %d with the same email, course and role (source_updated_at %s < %s)',
                    $firstLine,
                    Timestamp::toIso($row->sourceUpdatedAt),
                    Timestamp::toIso($winnerUpdatedAt),
                ));
            }

            return $this->row($file, $record, $row, Action::Skip, Reason::DuplicateInFile, sprintf(
                'duplicate of line %d (same email, course and role); the first occurrence wins',
                $firstLine,
            ));
        }

        return new PendingWinner($record, $row, $index->isNameSource($row->email, $record->line));
    }

    /**
     * Rule 4 for the buffered winners, then recording the writes (apply only) and emission in file order.
     *
     * @param list<PlannedRow|PendingWinner> $buffer
     */
    private function flush(
        array $buffer,
        CsvFile $file,
        StoredState $state,
        ?PlannedWrites $writes,
        RowSink $sink,
        Counts $counts,
    ): void {
        $winners = array_filter($buffer, static fn ($item): bool => $item instanceof PendingWinner);
        $enrolments = $state->enrolments(array_values(array_map(
            static fn (PendingWinner $w): array => [$w->row->email, $w->row->courseCode],
            $winners,
        )));
        $people = $state->people(array_values(array_map(
            static fn (PendingWinner $w): string => $w->row->email,
            array_filter($winners, static fn (PendingWinner $w): bool => $w->isNameSource),
        )));

        $decisions = [];
        foreach ($winners as $position => $winner) {
            $decisions[$position] = $this->classifier->classify(
                $winner->row,
                $winner->isNameSource,
                $enrolments[InFileIndex::key($winner->row->email, $winner->row->courseCode)] ?? null,
                $winner->isNameSource ? ($people[$winner->row->email] ?? null) : null,
            );
            $writes?->add($winner->row, $decisions[$position]);
        }

        foreach ($buffer as $position => $item) {
            if ($item instanceof PendingWinner) {
                $decision = $decisions[$position];
                $item = $this->row(
                    $file,
                    $item->record,
                    $item->row,
                    $decision->action,
                    $decision->reason,
                    $decision->message,
                    $decision->changes,
                );
            }
            $counts->add($item->action, $item->reason);
            if ($item->decodedAsWindows1252) {
                $counts->addWindows1252Row();
            }
            if ($item->futureSourceUpdatedAt) {
                $counts->addFutureTimestampRow();
            }
            $sink->accept($item);
        }
    }

    /**
     * @param list<Change> $changes
     */
    private function row(
        CsvFile $file,
        CsvRecord $record,
        ValidRow|Rejection $row,
        Action $action,
        Reason $reason,
        ?string $message,
        array $changes = [],
    ): PlannedRow {
        $warning = $row instanceof ValidRow ? $row->futureWarning : null;

        return new PlannedRow(
            $record->line,
            $record->physicalLine,
            $action,
            $reason,
            $warning === null ? $message : implode('; ', array_filter([$message, $warning], is_string(...))),
            $row->email,
            $row->courseCode,
            $row->role,
            $changes,
            $file->columns->header,
            $record->values,
            $record->decodedAsWindows1252,
            $warning !== null,
        );
    }
}
