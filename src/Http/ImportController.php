<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use Closure;
use EnrolmentSync\Domain\Action;
use EnrolmentSync\Domain\Reason;
use EnrolmentSync\Exception\ConfigurationException;
use EnrolmentSync\Exception\InvalidPreviewTokenException;
use EnrolmentSync\Import\ImportService;
use EnrolmentSync\Import\Origin;
use EnrolmentSync\Import\PlannedRow;
use EnrolmentSync\Import\RowSink;
use EnrolmentSync\Report\FanOutSink;
use EnrolmentSync\Report\NdjsonRowWriter;
use EnrolmentSync\Report\RejectsCsvWriter;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * The /api/imports endpoints (ARCHITECTURE §9). Classification is the core's job: this class
 * only moves bytes between HTTP, the ImportStore and ImportService.
 */
final readonly class ImportController
{
    private const int DEFAULT_LIMIT = 50;
    private const int MAX_LIMIT = 500;

    public function __construct(
        private ImportService $service,
        private ImportStore $store,
    ) {
    }

    /** POST /api/imports: store the upload, preview it, keep the results for the other endpoints. */
    public function create(Request $request): Response
    {
        [$uploadPath, $fileName] = Upload::fromRequest($request);

        $id = $this->store->create();
        try {
            if (!copy($uploadPath, $this->store->draftPath($id, 'upload.csv'))) {
                throw new RuntimeException('Cannot copy the uploaded file into the import store.');
            }
            $preview = $this->preview($id, $fileName);
        } catch (Throwable $e) {
            $this->store->delete($id);
            throw $e;
        }

        return Response::json(201, $preview, ['Location' => '/api/imports/' . $id]);
    }

    /** GET /api/imports/{id} */
    public function show(string $id): Response
    {
        return Response::json(200, $this->importPreview($id));
    }

    /** GET /api/imports/{id}/rows?action=&reason=&q=&offset=&limit= */
    public function rows(Request $request, string $id): Response
    {
        $action = self::enumParameter($request, 'action', Action::class);
        $reason = self::enumParameter($request, 'reason', Reason::class);
        $q = mb_strtolower(trim($request->queryParameter('q') ?? ''));

        $matches = static function (array $row) use ($action, $reason, $q): bool {
            return ($action === null || $row['action'] === $action)
                && ($reason === null || $row['reason'] === $reason)
                && ($q === '' || self::contains($row['email'] ?? null, $q)
                    || self::contains($row['course_code'] ?? null, $q));
        };

        return $this->page($request, $this->store->path($id, 'rows.ndjson'), $matches);
    }

    /** GET /api/imports/{id}/removals?offset=&limit= */
    public function removals(Request $request, string $id): Response
    {
        return $this->page($request, $this->store->path($id, 'removals.ndjson'), static fn (array $row): bool => true);
    }

    /** GET /api/imports/{id}/rejects.csv */
    public function rejects(string $id): Response
    {
        return Response::file($this->store->path($id, 'rejects.csv'), [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="rejects.csv"',
        ]);
    }

    /**
     * POST /api/imports/{id}/apply with {"token":"..."}.
     *
     * Holding the import's file lock while checking for result.json and applying means a second,
     * simultaneous apply of the same preview waits, then sees the result and gets already_applied.
     */
    public function apply(Request $request, string $id): Response
    {
        $upload = $this->store->path($id, 'upload.csv');
        $token = self::token($request);

        $result = $this->store->exclusively($id, function () use ($id, $upload, $token): array {
            if ($this->store->readJson($id, 'result.json') !== null) {
                throw HttpException::alreadyApplied();
            }
            $fileName = $this->store->readJson($id, 'preview.json')['file_name'] ?? null;
            $result = $this->service->apply(
                $upload,
                is_string($fileName) ? $fileName : 'upload.csv',
                Origin::Api,
                $token,
                self::discard(),
            )->toArray();
            $this->store->writeJson($id, 'result.json', $result);

            return $result;
        });

        return Response::json(200, $result);
    }

    /**
     * Runs the core preview, streaming rows, removals and rejects into the store.
     *
     * @return array<string, mixed> the ImportPreview
     */
    private function preview(string $id, string $fileName): array
    {
        $rows = $this->store->openTemporary($id, 'rows.ndjson');
        $removals = $this->store->openTemporary($id, 'removals.ndjson');
        $rejectsStream = $this->store->openTemporary($id, 'rejects.csv');
        $rejects = new RejectsCsvWriter($rejectsStream);

        $summary = $this->service->preview(
            $this->store->draftPath($id, 'upload.csv'),
            $fileName,
            Origin::Api,
            new FanOutSink(new NdjsonRowWriter($rows), $rejects),
            new NdjsonRowWriter($removals),
        );
        $rejects->finish();
        foreach ([$rows, $removals, $rejectsStream] as $stream) {
            fclose($stream);
        }
        foreach (['rows.ndjson', 'removals.ndjson', 'rejects.csv'] as $file) {
            $this->store->publish($id, $file);
        }

        if ($summary->token === null) {
            throw new ConfigurationException('APP_SECRET is not set; the HTTP API cannot issue preview tokens.');
        }
        $this->store->writeJson($id, 'preview.json', [
            'id' => $id,
            'file_name' => $summary->fileName,
            'file_sha256' => $summary->fileSha256,
            'created_at' => $summary->createdAt->format(DATE_ATOM),
            'total_rows' => $summary->totalRows,
            'counts' => $summary->counts->toArray(),
            'removals' => $summary->removals,
            'windows1252_rows' => $summary->windows1252Rows,
            'future_timestamp_rows' => $summary->futureTimestampRows,
            'apply_refusal' => $summary->applyRefusalArray(),
            'token' => $summary->token->value,
            'token_expires_at' => $summary->token->expiresAt->format(DATE_ATOM),
        ]);

        return $this->importPreview($id);
    }

    /**
     * @return array<string, mixed>
     */
    private function importPreview(string $id): array
    {
        $result = $this->store->readJson($id, 'result.json');

        return [
            ...$this->store->readJson($id, 'preview.json') ?? [],
            'status' => $result === null ? 'previewed' : 'applied',
            'result' => $result,
        ];
    }

    /**
     * Streams an NDJSON file, counting the lines that match and keeping one page of them.
     *
     * @param Closure(array<string, mixed>): bool $matches
     */
    private function page(Request $request, string $path, Closure $matches): Response
    {
        $offset = self::integerParameter($request, 'offset', 0, 0);
        $limit = min(self::integerParameter($request, 'limit', self::DEFAULT_LIMIT, 1), self::MAX_LIMIT);

        $stream = fopen($path, 'rb');
        if ($stream === false) {
            throw new RuntimeException(sprintf('Cannot read "%s".', $path));
        }
        $total = 0;
        $page = [];
        while (($line = fgets($stream)) !== false) {
            /** @var array<string, mixed> $row */
            $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            if (!$matches($row)) {
                continue;
            }
            if ($total >= $offset && count($page) < $limit) {
                $page[] = $row;
            }
            $total++;
        }
        fclose($stream);

        return Response::json(200, ['total' => $total, 'offset' => $offset, 'limit' => $limit, 'rows' => $page]);
    }

    private static function contains(mixed $value, string $needle): bool
    {
        return is_string($value) && str_contains(mb_strtolower($value), $needle);
    }

    /**
     * @param class-string<Action|Reason> $enum
     */
    private static function enumParameter(Request $request, string $name, string $enum): ?string
    {
        $value = $request->queryParameter($name);
        if ($value === null || $value === '') {
            return null;
        }
        if ($enum::tryFrom($value) === null) {
            throw HttpException::invalidRequest(sprintf(
                '"%s" must be one of %s.',
                $name,
                implode(', ', array_column($enum::cases(), 'value')),
            ));
        }

        return $value;
    }

    private static function integerParameter(Request $request, string $name, int $default, int $min): int
    {
        $value = $request->queryParameter($name);
        if ($value === null || $value === '') {
            return $default;
        }
        if (preg_match('/^\d{1,9}$/', $value) !== 1 || (int) $value < $min) {
            throw HttpException::invalidRequest(sprintf('"%s" must be an integer >= %d.', $name, $min));
        }

        return (int) $value;
    }

    /**
     * The token from a {"token":"..."} body. A body that is not a JSON object is a bad request;
     * a missing or empty token is an invalid token.
     */
    private static function token(Request $request): string
    {
        $body = json_decode($request->body);
        if (!$body instanceof stdClass) {
            throw HttpException::invalidRequest('The request body must be a JSON object: {"token": "..."}.');
        }
        $token = $body->token ?? null;
        if (!is_string($token) || $token === '') {
            throw new InvalidPreviewTokenException(
                'The request has no preview token. Preview the file and apply with its token.',
            );
        }

        return $token;
    }

    /** Apply needs a row sink; the API reports only the counts, so the rows are dropped. */
    private static function discard(): RowSink
    {
        return new class implements RowSink {
            public function accept(PlannedRow $row): void
            {
            }
        };
    }
}
