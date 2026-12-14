<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use DateTimeImmutable;

/**
 * Result of ImportService::preview(); the rows themselves went to the RowSink.
 */
final readonly class PreviewSummary
{
    /** Rows that were not valid UTF-8 and were read as Windows-1252. */
    public int $windows1252Rows;

    public function __construct(
        public string $fileName,
        public string $fileSha256,
        public DateTimeImmutable $createdAt,
        public int $totalRows,
        public Counts $counts,
        public int $removals,
        /** sync_state.revision the preview was computed against (0 without a schema) */
        public int $revision,
        /** null when APP_SECRET is not configured */
        public ?PreviewToken $token,
    ) {
        $this->windows1252Rows = $counts->windows1252Rows();
    }

    /**
     * @return array{
     *     file_name: string, file_sha256: string, created_at: string, total_rows: int,
     *     counts: array{actions: array<string, int>, reasons: array<string, int>},
     *     removals: int, revision: int, token: ?string, token_expires_at: ?string, windows1252_rows: int
     * }
     */
    public function toArray(): array
    {
        return [
            'file_name' => $this->fileName,
            'file_sha256' => $this->fileSha256,
            'created_at' => $this->createdAt->format(DATE_ATOM),
            'total_rows' => $this->totalRows,
            'counts' => $this->counts->toArray(),
            'removals' => $this->removals,
            'revision' => $this->revision,
            'token' => $this->token?->value,
            'token_expires_at' => $this->token?->expiresAt->format(DATE_ATOM),
            'windows1252_rows' => $this->windows1252Rows,
        ];
    }
}
