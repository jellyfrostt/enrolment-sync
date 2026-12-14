<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration\Http;

use EnrolmentSync\Http\Request;
use EnrolmentSync\Tests\Support\CsvBuilder;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Upload + preview, and reading a preview back: GET import, rows, removals, rejects.csv, errors.
 */
final class ImportApiTest extends HttpTestCase
{
    public function testUploadingTheSampleReturnsItsPreview(): void
    {
        $response = $this->upload((string) file_get_contents(self::SAMPLE), 'enrolments_sample.csv');

        self::assertSame(201, $response->status, $response->body());
        $preview = self::json($response);
        self::assertIsString($preview['id']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $preview['id']);
        self::assertSame('/api/imports/' . $preview['id'], $response->headers['Location'] ?? null);
        self::assertSame([
            'id', 'file_name', 'file_sha256', 'created_at', 'total_rows', 'counts', 'removals', 'windows1252_rows',
            'future_timestamp_rows', 'apply_refusal', 'token', 'token_expires_at', 'status', 'result',
        ], array_keys($preview));
        self::assertSame('enrolments_sample.csv', $preview['file_name']);
        self::assertSame(hash_file('sha256', self::SAMPLE), $preview['file_sha256']);
        self::assertSame('2026-12-14T00:00:00+00:00', $preview['created_at']);
        self::assertSame(36, $preview['total_rows']);
        self::assertSame([
            'actions' => ['create' => 32, 'update' => 0, 'unchanged' => 0, 'skip' => 2, 'conflict' => 2],
            'reasons' => [
                'ok' => 32, 'invalid_email' => 1, 'missing_field' => 1, 'bad_date' => 0, 'ends_before_start' => 0,
                'role_conflict_in_file' => 2, 'stale_source' => 0, 'duplicate_in_file' => 0,
            ],
        ], $preview['counts']);
        self::assertSame(0, $preview['removals']);
        self::assertSame(0, $preview['windows1252_rows']);
        self::assertSame(0, $preview['future_timestamp_rows']);
        self::assertNull($preview['apply_refusal']);
        self::assertIsString($preview['token']);
        self::assertSame('2026-12-14T00:30:00+00:00', $preview['token_expires_at']);
        self::assertSame('previewed', $preview['status']);
        self::assertNull($preview['result']);
        self::assertSame([], $this->existingTables(), 'a preview writes nothing to the database');
    }

    public function testPreviewCountsRowsReadAsWindows1252(): void
    {
        $csv = CsvBuilder::csv([
            ['email' => 'zoe@example.com', 'first_name' => 'Zoe'],
            ['email' => 'mei@example.com', 'first_name' => 'Mei'],
        ]);

        $response = $this->upload(str_replace('Zoe', "Zo\xEB", $csv));

        self::assertSame(201, $response->status, $response->body());
        self::assertSame(1, self::json($response)['windows1252_rows']);
    }

    public function testPreviewCountsRowsWithAFutureSourceUpdatedAtAndShowsTheWarning(): void
    {
        $response = $this->upload(CsvBuilder::csv([
            ['email' => 'zoe@example.com', 'source_updated_at' => '2027-03-01T08:00:00'],
            ['email' => 'mei@example.com'],
        ]));

        self::assertSame(201, $response->status, $response->body());
        $preview = self::json($response);
        self::assertSame(1, $preview['future_timestamp_rows']);
        self::assertSame(
            ['actions' => ['create' => 2, 'update' => 0, 'unchanged' => 0, 'skip' => 0, 'conflict' => 0]],
            array_intersect_key((array) $preview['counts'], ['actions' => true]),
        );
        self::assertIsString($preview['id']);
        $rows = self::json($this->get('/api/imports/' . $preview['id'] . '/rows'))['rows'] ?? null;
        self::assertIsArray($rows);
        self::assertIsArray($rows[0]);
        self::assertIsString($rows[0]['message'] ?? null);
        self::assertStringStartsWith(
            'source_updated_at "2027-03-01T08:00:00" is more than 24 hours in the future',
            $rows[0]['message'],
        );
    }

    public function testGetReturnsTheSamePreview(): void
    {
        $preview = $this->uploadSample();
        $id = $preview['id'];
        self::assertIsString($id);

        $response = $this->get('/api/imports/' . $id);

        self::assertSame(200, $response->status);
        self::assertSame($preview, self::json($response));
    }

    public function testRowsArePagedInFileOrder(): void
    {
        $id = $this->uploadSample()['id'];
        self::assertIsString($id);

        $first = self::json($this->get("/api/imports/$id/rows"));
        self::assertSame(36, $first['total']);
        self::assertSame(0, $first['offset']);
        self::assertSame(50, $first['limit']);
        self::assertSame(range(1, 36), self::column($first, 'line'));
        self::assertIsArray($first['rows']);
        self::assertSame([
            'line' => 1,
            'physical_line' => 2,
            'action' => 'create',
            'reason' => 'ok',
            'message' => null,
            'email' => 'user1@example.com',
            'course_code' => 'PHY210',
            'role' => 'student',
        ], array_diff_key((array) $first['rows'][0], ['changes' => true]));

        $page = self::json($this->get("/api/imports/$id/rows", ['offset' => '10', 'limit' => '5']));
        self::assertSame(36, $page['total']);
        self::assertSame([10, 5], [$page['offset'], $page['limit']]);
        self::assertSame([11, 12, 13, 14, 15], self::column($page, 'line'));

        $past = self::json($this->get("/api/imports/$id/rows", ['offset' => '100']));
        self::assertSame([36, []], [$past['total'], $past['rows']]);

        $capped = self::json($this->get("/api/imports/$id/rows", ['limit' => '100000']));
        self::assertSame(500, $capped['limit']);
    }

    /**
     * @param array<string, string> $query
     * @param list<int> $lines
     */
    #[DataProvider('filters')]
    public function testRowFilters(array $query, int $total, array $lines): void
    {
        $id = $this->uploadSample()['id'];
        self::assertIsString($id);

        $page = self::json($this->get("/api/imports/$id/rows", $query + ['limit' => '3']));

        self::assertSame($total, $page['total']);
        self::assertSame($lines, self::column($page, 'line'));
    }

    /**
     * @return iterable<string, array{array<string, string>, int, list<int>}>
     */
    public static function filters(): iterable
    {
        yield 'action' => [['action' => 'skip'], 2, [5, 10]];
        yield 'action, last page' => [['action' => 'create', 'offset' => '30'], 32, [35, 36]];
        yield 'reason' => [['reason' => 'role_conflict_in_file'], 2, [15, 16]];
        yield 'action and reason' => [['action' => 'skip', 'reason' => 'invalid_email'], 1, [5]];
        yield 'action and reason that never meet' => [['action' => 'create', 'reason' => 'invalid_email'], 0, []];
        yield 'q matches an email, case-insensitively' => [['q' => 'USER15@'], 2, [15, 16]];
        yield 'q matches a course code' => [['q' => 'phy2'], 3, [1, 23, 36]];
        yield 'q with action' => [['q' => 'hist', 'action' => 'create'], 6, [7, 17, 19]];
        yield 'empty values mean no filter' => [['action' => '', 'reason' => '', 'q' => ''], 36, [1, 2, 3]];
    }

    /**
     * @param array<string, mixed> $query
     */
    #[DataProvider('badQueries')]
    public function testInvalidQueryParametersAreBadRequests(string $endpoint, array $query): void
    {
        $id = $this->uploadSample()['id'];
        self::assertIsString($id);

        self::assertError(400, 'invalid_request', $this->kernel()->handle(
            new Request('GET', "/api/imports/$id/$endpoint", $query),
        ));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function badQueries(): iterable
    {
        yield 'unknown action' => ['rows', ['action' => 'delete']];
        yield 'unknown reason' => ['rows', ['reason' => 'typo']];
        yield 'action as array' => ['rows', ['action' => ['skip']]];
        yield 'negative offset' => ['rows', ['offset' => '-1']];
        yield 'text offset' => ['rows', ['offset' => 'ten']];
        yield 'zero limit' => ['rows', ['limit' => '0']];
        yield 'fractional limit' => ['rows', ['limit' => '1.5']];
        yield 'removals: bad offset' => ['removals', ['offset' => 'x']];
        yield 'removals: bad limit' => ['removals', ['limit' => '-5']];
    }

    public function testRemovalsArePagedByEmailThenCourse(): void
    {
        // Stored enrolments that the sample does not contain, written in a scrambled order.
        $this->apply(CsvBuilder::csv([
            ['email' => 'zed@example.com', 'course_code' => 'CS101'],
            ['email' => 'amy@example.com', 'course_code' => 'PHY210'],
            ['email' => 'zed@example.com', 'course_code' => 'ART100', 'role' => 'teacher'],
            ['email' => 'amy@example.com', 'course_code' => 'BIO150'],
            ['email' => 'user1@example.com', 'course_code' => 'PHY210'],
        ]));

        $preview = $this->uploadSample();
        self::assertSame(4, $preview['removals']);
        $id = $preview['id'];
        self::assertIsString($id);

        $all = self::json($this->get("/api/imports/$id/removals"));
        self::assertSame(['total' => 4, 'offset' => 0, 'limit' => 50, 'rows' => [
            ['email' => 'amy@example.com', 'course_code' => 'BIO150', 'role' => 'student'],
            ['email' => 'amy@example.com', 'course_code' => 'PHY210', 'role' => 'student'],
            ['email' => 'zed@example.com', 'course_code' => 'ART100', 'role' => 'teacher'],
            ['email' => 'zed@example.com', 'course_code' => 'CS101', 'role' => 'student'],
        ]], $all);

        $page = self::json($this->get("/api/imports/$id/removals", ['offset' => '1', 'limit' => '2']));
        self::assertSame(4, $page['total']);
        self::assertSame(['PHY210', 'ART100'], self::column($page, 'course_code'));
    }

    public function testRejectsCsvHasTheSkippedAndConflictingRowsWithTheirRawValues(): void
    {
        $id = $this->uploadSample()['id'];
        self::assertIsString($id);

        $response = $this->get("/api/imports/$id/rejects.csv");

        self::assertSame(200, $response->status);
        self::assertSame('text/csv; charset=utf-8', $response->headers['Content-Type'] ?? null);
        self::assertSame('attachment; filename="rejects.csv"', $response->headers['Content-Disposition'] ?? null);
        self::assertSame('nosniff', $response->headers['X-Content-Type-Options'] ?? null);
        $body = $response->body();
        self::assertSame((string) strlen($body), $response->headers['Content-Length'] ?? null);
        self::assertStringStartsWith("\xEF\xBB\xBF", $body);
        $lines = explode("\r\n", rtrim(substr($body, 3), "\r\n"));
        self::assertCount(5, $lines, 'header + 4 rejected rows');
        self::assertSame(
            '"email","first_name","last_name","course_code","role","starts_at","ends_at","status",'
            . '"source_updated_at","notes","_line","_physical_line","_action","_reason","_message","_extra_fields"',
            $lines[0],
        );
        self::assertStringStartsWith('"john@example.com@example.com","Mei","Doe","MATH200",', $lines[1]);
        self::assertStringContainsString('"5","6","skip","invalid_email"', $lines[1]);
        self::assertStringStartsWith('"user10@example.com","Omar","","BIO150",', $lines[2]);
        self::assertStringContainsString('"10","11","skip","missing_field"', $lines[2]);
        self::assertStringContainsString('"15","16","conflict","role_conflict_in_file"', $lines[3]);
        self::assertStringStartsWith('"USER15@EXAMPLE.COM","Wiremu","Garcia",', $lines[4], 'raw, not normalised');
        self::assertStringContainsString('"16","17","conflict","role_conflict_in_file"', $lines[4]);
    }

    public function testRejectsCsvEscapesCellsASpreadsheetWouldRunAsFormulas(): void
    {
        $response = $this->upload(CsvBuilder::csv([
            ['email' => 'ok@example.com'],
            ['email' => '=HYPERLINK("http://x")', 'first_name' => '+Ana', 'last_name' => '@Smith', 'role' => '-1'],
        ]));
        $id = self::json($response)['id'];
        self::assertIsString($id);

        $lines = explode("\r\n", rtrim($this->get("/api/imports/$id/rejects.csv")->body(), "\r\n"));

        self::assertCount(2, $lines);
        self::assertStringStartsWith('"\'=HYPERLINK(""http://x"")","\'+Ana","\'@Smith","CS101","\'-1",', $lines[1]);
    }

    public function testAFileWithAMissingColumnIsAnInvalidFileAndLeavesNothingBehind(): void
    {
        $response = $this->upload("email,first_name,course_code\na@example.com,Ana,CS101\n");

        self::assertError(422, 'invalid_file', $response);
        self::assertStringContainsString('last_name', $response->body());
        self::assertSame([], glob($this->storageDir . '/imports/*'));
    }

    public function testAnEmptyFileIsAnInvalidFile(): void
    {
        self::assertError(422, 'invalid_file', $this->upload(''));
    }

    public function testFileErrorsNameTheUploadedFileNotTheServerPath(): void
    {
        $response = $this->upload('', 'empty.csv');

        self::assertError(422, 'invalid_file', $response);
        self::assertSame('File "empty.csv" is empty.', self::errorMessage($response));
        self::assertStringNotContainsString($this->storageDir, $response->body());
        self::assertStringNotContainsString('upload.csv', $response->body());
    }

    public function testMissingUploadFieldIsABadRequest(): void
    {
        self::assertError(400, 'invalid_request', $this->kernel()->handle(
            new Request('POST', '/api/imports', files: ['other' => []]),
        ));
        self::assertError(400, 'invalid_request', $this->uploadFile(['error' => UPLOAD_ERR_NO_FILE]));
        self::assertError(400, 'invalid_request', $this->uploadFile(['error' => UPLOAD_ERR_PARTIAL]));
    }

    public function testUploadsOverTheLimitAreTooLarge(): void
    {
        self::assertError(413, 'file_too_large', $this->uploadFile(['error' => UPLOAD_ERR_INI_SIZE]));
        self::assertError(413, 'file_too_large', $this->uploadFile(['error' => UPLOAD_ERR_FORM_SIZE]));
        // Over post_max_size PHP drops the whole body: no $_FILES at all, only the Content-Length.
        $tooLong = ini_parse_quantity((string) ini_get('post_max_size')) + 1;
        self::assertError(413, 'file_too_large', $this->kernel()->handle(
            new Request('POST', '/api/imports', contentLength: $tooLong),
        ));
    }

    public function testServerSideUploadFailuresAreLoggedInternalErrors(): void
    {
        $response = $this->uploadFile(['error' => UPLOAD_ERR_CANT_WRITE]);

        self::assertError(500, 'internal_error', $response);
        self::assertStringNotContainsString('error 7', $response->body());
        self::assertStringContainsString('PHP could not store the upload (error 7)', $this->logged());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unknownImports(): iterable
    {
        yield 'unknown id' => [str_repeat('a', 32)];
        yield 'too short' => ['abc'];
        yield 'upper case' => [str_repeat('A', 32)];
        yield 'dot dot' => ['..'];
        yield 'encoded traversal' => ['..%2F..%2Fetc'];
    }

    #[DataProvider('unknownImports')]
    public function testUnknownOrMalformedIdsAreNotFound(string $id): void
    {
        foreach (['', '/rows', '/removals', '/rejects.csv'] as $suffix) {
            self::assertError(404, 'not_found', $this->get('/api/imports/' . $id . $suffix));
        }
        // The id is checked before the body, so even a malformed body gets the 404.
        self::assertError(404, 'not_found', $this->post('/api/imports/' . $id . '/apply', 'not json'));
    }

    public function testAPathTraversalIdNeverReachesTheFilesystem(): void
    {
        // A directory outside the import store that has every file an import would have.
        $outside = $this->storageDir . '/secret';
        mkdir($outside);
        file_put_contents($outside . '/preview.json', '{"leaked":true}');
        file_put_contents($outside . '/rejects.csv', 'leaked');

        self::assertError(404, 'not_found', $this->get('/api/imports/../secret'));
        self::assertError(404, 'not_found', $this->get('/api/imports/..%2Fsecret/rejects.csv'));
    }

    public function testUnknownRoutesAreNotFound(): void
    {
        self::assertError(404, 'not_found', $this->get('/api/nope'));
        self::assertError(404, 'not_found', $this->get('/'));
        self::assertError(404, 'not_found', $this->get('/index.php'));
        self::assertError(404, 'not_found', $this->post('/api/health'));
        self::assertError(404, 'not_found', $this->get('/api/imports'));
    }

    public function testHealthChecksTheDatabase(): void
    {
        $response = $this->get('/api/health');

        self::assertSame(200, $response->status);
        self::assertSame(['status' => 'ok', 'database' => 'ok'], self::json($response));
    }

    public function testHealthIsUnavailableWhenTheDatabaseIsDown(): void
    {
        $this->env = ['DB_HOST' => '127.0.0.1', 'DB_PORT' => '1'];

        $response = $this->get('/api/health');

        self::assertError(503, 'database_unavailable', $response);
        self::assertStringNotContainsString('127.0.0.1', $response->body(), 'connection details stay in the log');
        self::assertStringContainsString('DatabaseException', $this->logged());
    }

    /**
     * @param array<string, mixed> $page
     * @return list<mixed>
     */
    private static function column(array $page, string $key): array
    {
        self::assertIsArray($page['rows']);

        return array_map(
            static fn (mixed $row): mixed => is_array($row) ? $row[$key] ?? null : null,
            array_values($page['rows']),
        );
    }
}
