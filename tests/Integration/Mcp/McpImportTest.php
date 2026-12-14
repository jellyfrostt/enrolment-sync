<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration\Mcp;

use EnrolmentSync\Config\DatabaseConfig;
use EnrolmentSync\Database\Database;
use EnrolmentSync\Database\Schema;
use EnrolmentSync\Import\ImportService;
use EnrolmentSync\Import\PreviewTokens;
use EnrolmentSync\Mcp\FileRoot;
use EnrolmentSync\Mcp\ImportTools;
use EnrolmentSync\Mcp\ImportToolSchemas;
use EnrolmentSync\Mcp\StdioServer;
use EnrolmentSync\Tests\Support\CsvBuilder;
use EnrolmentSync\Tests\Support\IntegrationTestCase;
use EnrolmentSync\Tests\Support\JsonRpcMessages;

/**
 * preview_import -> apply_import through the MCP server, against the test database.
 */
final class McpImportTest extends IntegrationTestCase
{
    use JsonRpcMessages;

    private const string REPOSITORY = __DIR__ . '/../../..';
    private const string SAMPLE = 'sample/enrolments_sample.csv';

    public function testPreviewThenApplyWithItsTokenImportsTheSample(): void
    {
        $preview = $this->call(self::REPOSITORY, 'preview_import', ['file_path' => self::SAMPLE]);

        self::assertFalse(self::at($preview, 'result.isError'), self::toolText($preview));
        self::assertSame(36, self::at($preview, 'result.structuredContent.total_rows'));
        self::assertSame(
            ['create' => 32, 'update' => 0, 'unchanged' => 0, 'skip' => 2, 'conflict' => 2],
            self::at($preview, 'result.structuredContent.counts.actions'),
        );
        self::assertSame(0, self::at($preview, 'result.structuredContent.removals'));
        $attention = self::at($preview, 'result.structuredContent.rows_needing_attention');
        self::assertIsArray($attention);
        self::assertSame([5, 10, 15, 16], array_column($attention, 'line'));
        self::assertSame(
            hash_file('sha256', self::REPOSITORY . '/' . self::SAMPLE),
            self::at($preview, 'result.structuredContent.file_sha256'),
        );
        $token = self::at($preview, 'result.structuredContent.token');
        self::assertIsString($token);
        self::assertStringContainsString($token, self::toolText($preview), 'the model must see the token');
        self::assertSame([], $this->existingTables(), 'preview must not write anything');

        $apply = $this->call(self::REPOSITORY, 'apply_import', ['file_path' => self::SAMPLE, 'token' => $token]);

        self::assertFalse(self::at($apply, 'result.isError'), self::toolText($apply));
        self::assertSame(32, self::at($apply, 'result.structuredContent.counts.actions.create'));
        self::assertSame(32, $this->intScalar('SELECT count(*) FROM enrolments'));
        self::assertSame(
            [['origin' => 'mcp', 'file_name' => self::SAMPLE]],
            $this->rows('SELECT origin, file_name FROM import_runs'),
        );
    }

    public function testPreviewListsUpdatesWithTheirChangesAndRemovals(): void
    {
        $this->apply(CsvBuilder::csv([
            ['email' => 'kept@example.com', 'first_name' => 'Old'],
            ['email' => 'gone@example.com', 'course_code' => 'MATH200'],
        ]));
        $file = $this->temporaryFile(CsvBuilder::csv([
            ['email' => 'kept@example.com', 'first_name' => 'New', 'source_updated_at' => '2026-03-01T08:00:00'],
        ]));

        $preview = $this->call(dirname($file), 'preview_import', ['file_path' => basename($file)]);

        self::assertSame('update', self::at($preview, 'result.structuredContent.rows_needing_attention.0.action'));
        self::assertContains(
            ['field' => 'first_name', 'from' => 'Old', 'to' => 'New'],
            (array) self::at($preview, 'result.structuredContent.rows_needing_attention.0.changes'),
        );
        self::assertSame(1, self::at($preview, 'result.structuredContent.removals'));
        self::assertSame('gone@example.com', self::at($preview, 'result.structuredContent.first_removals.0.email'));
        self::assertStringContainsString('first_name: Old -> New', self::toolText($preview));
    }

    public function testPreviewSaysWhichRowsWereReadAsWindows1252(): void
    {
        $csv = CsvBuilder::csv([['email' => 'zoe@example.com', 'first_name' => 'Zoe']]);
        $file = $this->temporaryFile(str_replace('Zoe', "Zo\xEB", $csv));

        $preview = $this->call(dirname($file), 'preview_import', ['file_path' => basename($file)]);

        self::assertSame(1, self::at($preview, 'result.structuredContent.windows1252_rows'));
        self::assertStringContainsString(
            '1 row was not valid UTF-8 and was read as Windows-1252',
            self::toolText($preview),
        );
    }

    public function testPreviewWarnsAboutRowsWithAFutureSourceUpdatedAt(): void
    {
        $file = $this->temporaryFile(CsvBuilder::csv([
            ['email' => 'today@example.com'],
            ['email' => 'zoe@example.com', 'source_updated_at' => '2027-03-01T08:00:00'],
        ]));

        $preview = $this->call(dirname($file), 'preview_import', ['file_path' => basename($file)]);

        self::assertSame(1, self::at($preview, 'result.structuredContent.future_timestamp_rows'));
        self::assertSame(2, self::at($preview, 'result.structuredContent.counts.actions.create'));
        self::assertStringContainsString(
            "\nWarning: 1 row has a source_updated_at further in the future than MAX_FUTURE_SKEW (it is"
            . " classified as usual, but later corrections with earlier timestamps would be skipped as"
            . " stale_source): line 2.\n",
            self::toolText($preview),
        );
    }

    public function testPreviewSaysWhenApplyImportWillRefuseTheFile(): void
    {
        $this->apply(CsvBuilder::csv([['email' => 'stored@example.com']]));
        $file = $this->temporaryFile(CsvBuilder::csv([['email' => 'broken']]));

        $preview = $this->call(dirname($file), 'preview_import', ['file_path' => basename($file)]);

        self::assertFalse(self::at($preview, 'result.isError'), self::toolText($preview));
        $message = sprintf(
            'Cannot apply "%s": it has no valid rows that can be applied (invalid rows and rows in a role conflict'
            . ' do not count). Applying it would delete every stored enrolment that the file does not mention.',
            basename($file),
        );
        self::assertSame(
            ['code' => 'no_valid_rows', 'message' => $message],
            self::at($preview, 'result.structuredContent.apply_refusal'),
        );
        $text = self::toolText($preview);
        self::assertStringContainsString("\napply_import will refuse this file (no_valid_rows): $message\n", $text);
        self::assertStringContainsString(
            "\nEnrolments not in the file: 1 (none will be removed, because apply_import will refuse this file).\n",
            $text,
        );
        self::assertStringNotContainsString('To apply exactly this preview', $text);
    }

    public function testStructuredContentHasExactlyTheFieldsOfTheOutputSchema(): void
    {
        $preview = $this->call(self::REPOSITORY, 'preview_import', ['file_path' => self::SAMPLE]);
        $schema = ImportToolSchemas::preview();

        self::assertNull(self::at($preview, 'result.structuredContent.apply_refusal'));
        $fields = array_keys((array) self::at($preview, 'result.structuredContent'));
        self::assertSame(self::at($schema, 'outputSchema.required'), $fields);
        self::assertSame(array_keys((array) self::at($schema, 'outputSchema.properties')), $fields);
    }

    public function testApplyWithoutATokenIsRefusedAndWritesNothing(): void
    {
        $response = $this->call(self::REPOSITORY, 'apply_import', ['file_path' => self::SAMPLE]);

        self::assertRefused('invalid_token', $response);
        self::assertStringContainsString('Call preview_import first', self::toolText($response));
        self::assertSame([], $this->existingTables());
    }

    public function testTokenForOtherContentAtTheSamePathIsRefused(): void
    {
        $file = $this->temporaryFile(CsvBuilder::csv([['email' => 'first@example.com']]));
        $token = $this->previewToken($file);
        file_put_contents($file, CsvBuilder::csv([['email' => 'swapped@example.com']]));

        $response = $this->call(dirname($file), 'apply_import', ['file_path' => basename($file), 'token' => $token]);

        self::assertRefused('preview_outdated', $response);
        self::assertStringContainsString('not the one that was previewed', self::toolText($response));
        self::assertSame([], $this->existingTables(), 'the refused apply must roll back completely');
    }

    public function testTamperedTokenIsRefused(): void
    {
        $file = $this->temporaryFile(CsvBuilder::csv([[]]));
        $token = $this->previewToken($file);
        [$payload, $signature] = explode('.', $token);
        $claims = (array) json_decode((string) base64_decode(strtr($payload, '-_', '+/')), true);
        $claims['exp'] = 4_102_444_800;
        $forged = rtrim(strtr(base64_encode((string) json_encode($claims)), '+/', '-_'), '=') . '.' . $signature;

        foreach ([$forged, $token . 'x', 'not-a-token'] as $bad) {
            self::assertRefused('invalid_token', $this->call(dirname($file), 'apply_import', [
                'file_path' => basename($file),
                'token' => $bad,
            ]));
        }
        self::assertSame([], $this->existingTables());
    }

    public function testTokenIsRefusedOnceAnotherImportChangedTheDatabase(): void
    {
        $file = $this->temporaryFile(CsvBuilder::csv([[]]));
        $token = $this->previewToken($file);
        $this->apply(CsvBuilder::csv([['email' => 'someone-else@example.com']]));

        $response = $this->call(dirname($file), 'apply_import', ['file_path' => basename($file), 'token' => $token]);

        self::assertRefused('preview_outdated', $response);
        self::assertSame(1, $this->intScalar('SELECT count(*) FROM import_runs'));
    }

    public function testExpiredTokenIsRefused(): void
    {
        $file = $this->temporaryFile(CsvBuilder::csv([[]]));
        $token = $this->previewToken($file);
        $this->clock->advance('+1801 seconds');

        $response = $this->call(dirname($file), 'apply_import', ['file_path' => basename($file), 'token' => $token]);

        self::assertRefused('preview_expired', $response);
    }

    public function testApplyIsRefusedWhileAnotherImportHoldsTheLock(): void
    {
        $file = $this->temporaryFile(CsvBuilder::csv([[]]));
        $token = $this->previewToken($file);
        $this->pdo()->exec('SELECT pg_advisory_lock(' . ImportService::LOCK_KEY . ')');
        try {
            $response = $this->call(dirname($file), 'apply_import', [
                'file_path' => basename($file),
                'token' => $token,
            ]);
        } finally {
            $this->pdo()->exec('SELECT pg_advisory_unlock(' . ImportService::LOCK_KEY . ')');
        }

        self::assertRefused('import_locked', $response);
    }

    public function testPathsOutsideTheRootAreRefused(): void
    {
        $file = $this->temporaryFile(CsvBuilder::csv([[]]));
        $upToFilesystemRoot = str_repeat('../', substr_count((string) realpath(self::REPOSITORY), '/'));

        foreach ([$upToFilesystemRoot . ltrim($file, '/'), $file] as $path) {
            $response = $this->call(self::REPOSITORY, 'preview_import', ['file_path' => $path]);

            self::assertRefused('invalid_file', $response);
            self::assertStringContainsString('outside the directory', self::toolText($response));
        }
    }

    public function testMissingFilesAndDirectoriesAreToolErrors(): void
    {
        foreach (['nope.csv', 'sample'] as $path) {
            $response = $this->call(self::REPOSITORY, 'preview_import', ['file_path' => $path]);
            self::assertRefused('invalid_file', $response);
        }
        self::assertRefused('invalid_file', $this->call(self::REPOSITORY, 'apply_import', [
            'file_path' => 'sample',
            'token' => 'whatever',
        ]));
    }

    public function testFileErrorsNameThePathRelativeToTheRoot(): void
    {
        $file = $this->temporaryFile('');

        $response = $this->call(dirname($file), 'preview_import', ['file_path' => basename($file)]);

        self::assertRefused('invalid_file', $response);
        self::assertSame(sprintf('invalid_file: File "%s" is empty.', basename($file)), self::toolText($response));
    }

    public function testAnUnreachableDatabaseIsAToolErrorAndTheServerCarriesOn(): void
    {
        $config = self::config()->database;
        $unreachable = new DatabaseConfig('127.0.0.1', 1, $config->name, $config->user, $config->password);
        $tools = new ImportTools(
            new ImportService(
                new Database($unreachable),
                new Schema(),
                new PreviewTokens('test-secret', 1800, $this->clock),
                $this->clock,
                0,
            ),
            FileRoot::at(self::REPOSITORY),
        );
        $server = new StdioServer($tools, self::log());

        $response = self::decode($server->handle(self::toolCall(1, 'preview_import', ['file_path' => self::SAMPLE])));

        self::assertRefused('database_unavailable', $response);
        self::assertSame([], self::at(self::decode($server->handle(self::request(2, 'ping'))), 'result'));
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<mixed>
     */
    private function call(string $root, string $tool, array $arguments): array
    {
        $server = new StdioServer(new ImportTools($this->service(), FileRoot::at($root)), self::log());

        return self::decode($server->handle(self::toolCall(1, $tool, $arguments)));
    }

    private function previewToken(string $file): string
    {
        $preview = $this->call(dirname($file), 'preview_import', ['file_path' => basename($file)]);
        $token = self::at($preview, 'result.structuredContent.token');
        self::assertIsString($token, self::toolText($preview));

        return $token;
    }

    /**
     * @param array<mixed> $response
     */
    private static function assertRefused(string $errorCode, array $response): void
    {
        self::assertTrue(self::at($response, 'result.isError'), 'expected a tool error');
        self::assertArrayNotHasKey('structuredContent', (array) self::at($response, 'result'));
        self::assertStringStartsWith($errorCode . ': ', self::toolText($response));
    }

    /**
     * @return resource
     */
    private static function log()
    {
        $log = fopen('php://memory', 'w+b');
        self::assertNotFalse($log);

        return $log;
    }
}
