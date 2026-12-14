<?php

declare(strict_types=1);

namespace EnrolmentSync\Mcp;

use EnrolmentSync\Exception\ConfigurationException;
use EnrolmentSync\Exception\InvalidPreviewTokenException;
use EnrolmentSync\Exception\SyncException;
use EnrolmentSync\Import\Counts;
use EnrolmentSync\Import\ImportService;
use EnrolmentSync\Import\Origin;
use EnrolmentSync\Import\PlannedRow;
use EnrolmentSync\Import\Removal;
use EnrolmentSync\Report\FanOutSink;

/**
 * preview_import and apply_import: a thin adapter over ImportService. Every rule (validation,
 * classification, token checks, locking) lives in the core; this class only checks arguments,
 * keeps file access inside the root, and turns results and SyncExceptions into tool results.
 */
final readonly class ImportTools implements ToolSet
{
    private const int MAX_ATTENTION_ROWS = 50;
    private const int MAX_REMOVALS_SHOWN = 20;

    public function __construct(
        private ImportService $service,
        private FileRoot $root,
    ) {
    }

    public function definitions(): array
    {
        return [ImportToolSchemas::preview(), ImportToolSchemas::apply()];
    }

    public function call(string $name, array $arguments): array
    {
        try {
            return match ($name) {
                'preview_import' => $this->preview(self::strings($arguments, ['file_path'], [])),
                'apply_import' => $this->apply(self::strings($arguments, ['file_path'], ['token'])),
                default => throw JsonRpcError::invalidParams(sprintf('Unknown tool "%s".', $name)),
            };
        } catch (SyncException $e) {
            return [
                'content' => [['type' => 'text', 'text' => sprintf('%s: %s', $e->errorCode(), $e->getMessage())]],
                'isError' => true,
            ];
        }
    }

    /**
     * @param array<string, ?string> $arguments
     * @return array<string, mixed>
     */
    private function preview(array $arguments): array
    {
        $path = $this->root->resolve((string) $arguments['file_path']);
        $name = $this->root->relative($path);
        $sample = new PreviewSample(self::MAX_ATTENTION_ROWS, self::MAX_REMOVALS_SHOWN);
        $summary = $this->service->preview($path, $name, Origin::Mcp, $sample, $sample);
        $token = $summary->token
            ?? throw new ConfigurationException('APP_SECRET is not set, so no preview token can be issued.');
        $refusal = $summary->applyRefusal;

        $lines = [
            sprintf(
                'Preview of %s (sha256 %s): %d rows. Nothing has been written.',
                $name,
                $summary->fileSha256,
                $summary->totalRows,
            ),
            ...($refusal === null ? [] : [
                sprintf('apply_import will refuse this file (%s): %s', $refusal->errorCode(), $refusal->getMessage()),
            ]),
            self::countsLine($summary->counts),
            ...self::windows1252Line($summary->windows1252Rows),
            ...self::futureTimestampLine($summary->futureTimestampRows, $sample->futureTimestampLines),
            $refusal === null
                ? sprintf('Enrolments the file would remove: %d.', $summary->removals)
                : sprintf(
                    'Enrolments not in the file: %d (none will be removed, because apply_import will refuse'
                    . ' this file).',
                    $summary->removals,
                ),
            ...array_map(
                static fn (Removal $removal): string
                    => sprintf('  remove %s from %s (%s)', $removal->email, $removal->courseCode, $removal->role),
                $sample->removals,
            ),
            sprintf(
                'Rows to review (update, skip, conflict): %d, showing %d.',
                PreviewSample::rowsNeedingReview($summary->counts),
                count($sample->rows),
            ),
            ...array_map(self::rowLine(...), $sample->rows),
            '',
            ...($refusal === null ? [
                'To apply exactly this preview, call apply_import with the same file_path and this token:',
                $token->value,
                sprintf(
                    'It expires at %s and is refused if the file or the database changes before then.',
                    $token->expiresAt->format(DATE_ATOM),
                ),
            ] : ['Do not call apply_import with this file: fix the file and preview it again.']),
        ];

        return self::result(implode("\n", $lines), [
            'file_path' => $name,
            'file_sha256' => $summary->fileSha256,
            'total_rows' => $summary->totalRows,
            'counts' => $summary->counts->toArray(),
            'removals' => $summary->removals,
            'windows1252_rows' => $summary->windows1252Rows,
            'future_timestamp_rows' => $summary->futureTimestampRows,
            'apply_refusal' => $summary->applyRefusalArray(),
            'first_removals' => array_map(static fn (Removal $item): array => $item->toArray(), $sample->removals),
            'rows_needing_attention' => array_map(static fn (PlannedRow $row): array => $row->toArray(), $sample->rows),
            'token' => $token->value,
            'token_expires_at' => $token->expiresAt->format(DATE_ATOM),
        ]);
    }

    /**
     * @param array<string, ?string> $arguments
     * @return array<string, mixed>
     */
    private function apply(array $arguments): array
    {
        // The core applies without any check when the token is null, so never pass one through.
        $token = trim((string) $arguments['token']);
        if ($token === '') {
            throw new InvalidPreviewTokenException(
                'apply_import needs the token that preview_import returned for this file.'
                . ' Call preview_import first and review what it will change.',
            );
        }
        $path = $this->root->resolve((string) $arguments['file_path']);
        $name = $this->root->relative($path);
        $result = $this->service->apply($path, $name, Origin::Mcp, $token, new FanOutSink());

        return self::result(implode("\n", [
            sprintf('Applied %s (import run %d): %d rows.', $name, $result->runId, $result->totalRows),
            self::countsLine($result->counts),
            sprintf('Enrolments removed: %d.', $result->removed),
        ]), $result->toArray());
    }

    /**
     * Checks the arguments against the input schema: only known names, each a string.
     *
     * @param array<mixed> $arguments
     * @param list<string> $required
     * @param list<string> $optional
     * @return array<string, ?string>
     * @throws JsonRpcError
     */
    private static function strings(array $arguments, array $required, array $optional): array
    {
        $unknown = array_diff(array_map(strval(...), array_keys($arguments)), $required, $optional);
        if ($unknown !== []) {
            throw JsonRpcError::invalidParams(sprintf('Unknown argument "%s".', implode('", "', $unknown)));
        }
        $values = [];
        foreach ([...$required, ...$optional] as $name) {
            $value = $arguments[$name] ?? null;
            if ($value === null && in_array($name, $required, true)) {
                throw JsonRpcError::invalidParams(sprintf('The argument "%s" is required.', $name));
            }
            if ($value !== null && !is_string($value)) {
                throw JsonRpcError::invalidParams(sprintf('The argument "%s" must be a string.', $name));
            }
            $values[$name] = $value;
        }

        return $values;
    }

    /**
     * @param array<string, mixed> $structured
     * @return array<string, mixed>
     */
    private static function result(string $text, array $structured): array
    {
        return [
            'content' => [['type' => 'text', 'text' => $text]],
            'structuredContent' => $structured,
            'isError' => false,
        ];
    }

    /**
     * @return list<string> a warning when some rows were not valid UTF-8, else nothing
     */
    private static function windows1252Line(int $rows): array
    {
        if ($rows === 0) {
            return [];
        }

        return [$rows === 1
            ? 'Warning: 1 row was not valid UTF-8 and was read as Windows-1252; check its names.'
            : sprintf('Warning: %d rows were not valid UTF-8 and were read as Windows-1252; check their names.', $rows),
        ];
    }

    /**
     * @param list<int> $lines the first of those rows
     * @return list<string> a warning when some rows have a source_updated_at far in the future, else nothing
     */
    private static function futureTimestampLine(int $rows, array $lines): array
    {
        if ($rows === 0) {
            return [];
        }

        return [sprintf(
            'Warning: %d %s a source_updated_at further in the future than MAX_FUTURE_SKEW (%s classified as'
            . ' usual, but later corrections with earlier timestamps would be skipped as stale_source): %s %s%s.',
            $rows,
            $rows === 1 ? 'row has' : 'rows have',
            $rows === 1 ? 'it is' : 'they are',
            $rows === 1 ? 'line' : 'lines',
            implode(', ', $lines),
            $rows > count($lines) ? ', …' : '',
        )];
    }

    private static function countsLine(Counts $counts): string
    {
        ['actions' => $actions, 'reasons' => $reasons] = $counts->toArray();

        return sprintf('Actions: %s. Reasons: %s.', self::pairs($actions), self::pairs(array_filter($reasons)));
    }

    /**
     * @param array<string, int> $counts
     */
    private static function pairs(array $counts): string
    {
        $pairs = [];
        foreach ($counts as $key => $count) {
            $pairs[] = $key . ' ' . $count;
        }

        return implode(', ', $pairs);
    }

    private static function rowLine(PlannedRow $row): string
    {
        $text = sprintf(
            '  line %d: %s (%s) %s %s',
            $row->line,
            $row->action->value,
            $row->reason->value,
            $row->email ?? '-',
            $row->courseCode ?? '-',
        );
        if ($row->message !== null) {
            $text .= ': ' . $row->message;
        }
        foreach ($row->changes as $change) {
            $text .= sprintf("\n      %s: %s -> %s", $change->field, $change->from ?? 'none', $change->to ?? 'none');
        }

        return $text;
    }
}
