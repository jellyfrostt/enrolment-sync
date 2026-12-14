<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Mcp;

use EnrolmentSync\Mcp\FileRoot;
use EnrolmentSync\Mcp\ImportTools;
use EnrolmentSync\Mcp\JsonRpcError;
use EnrolmentSync\Mcp\StdioServer;
use EnrolmentSync\ServiceFactory;
use EnrolmentSync\Tests\Support\JsonRpcMessages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The tool definitions and argument checks; nothing here reaches the database.
 */
final class ImportToolsTest extends TestCase
{
    use JsonRpcMessages;

    private StdioServer $server;

    protected function setUp(): void
    {
        // The connection opens lazily, so an unreachable database is never touched here.
        $services = ServiceFactory::fromEnvironment([
            'DB_HOST' => 'unused.invalid',
            'DB_NAME' => 'unused',
            'DB_USER' => 'unused',
            'APP_SECRET' => 'unit-secret',
        ]);
        $log = fopen('php://memory', 'w+b');
        self::assertNotFalse($log);
        $this->server = new StdioServer(
            new ImportTools($services->importService(), FileRoot::at(sys_get_temp_dir())),
            $log,
        );
    }

    public function testExactlyTheTwoImportToolsAreListedWithInputAndOutputSchemas(): void
    {
        $tools = self::at(self::decode($this->server->handle(self::request(1, 'tools/list'))), 'result.tools');

        self::assertIsArray($tools);
        self::assertSame(['preview_import', 'apply_import'], array_column($tools, 'name'));
        self::assertSame(['file_path'], self::at($tools, '0.inputSchema.required'));
        self::assertSame(['file_path', 'token'], self::at($tools, '1.inputSchema.required'));
        self::assertTrue(self::at($tools, '0.annotations.readOnlyHint'));
        self::assertTrue(self::at($tools, '1.annotations.destructiveHint'));
        foreach ($tools as $index => $tool) {
            self::assertSame('object', self::at($tool, 'inputSchema.type'), "tool $index");
            self::assertFalse(self::at($tool, 'inputSchema.additionalProperties'), "tool $index");
            self::assertSame('object', self::at($tool, 'outputSchema.type'), "tool $index");
            self::assertIsString(self::at($tool, 'description'));
        }
        $previewOutput = self::at($tools, '0.outputSchema.required');
        self::assertIsArray($previewOutput);
        self::assertContains('token', $previewOutput);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function schemaViolations(): iterable
    {
        yield 'unknown tool' => ['delete_everything', ['file_path' => 'a.csv']];
        yield 'missing file_path' => ['preview_import', []];
        yield 'file_path not a string' => ['preview_import', ['file_path' => ['a.csv']]];
        yield 'unknown argument' => ['preview_import', ['file_path' => 'a.csv', 'force' => true]];
        yield 'token not a string' => ['apply_import', ['file_path' => 'a.csv', 'token' => 12]];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('schemaViolations')]
    public function testUnknownToolsAndSchemaInvalidArgumentsAreProtocolErrors(string $tool, array $arguments): void
    {
        $response = self::decode($this->server->handle(self::toolCall(1, $tool, $arguments)));

        self::assertSame(JsonRpcError::INVALID_PARAMS, self::at($response, 'error.code'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function withoutToken(): iterable
    {
        yield 'no token' => [['file_path' => 'a.csv']];
        yield 'null token' => [['file_path' => 'a.csv', 'token' => null]];
        yield 'blank token' => [['file_path' => 'a.csv', 'token' => "  \t"]];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('withoutToken')]
    public function testApplyWithoutATokenIsRefusedBeforeTouchingFileOrDatabase(array $arguments): void
    {
        $response = self::decode($this->server->handle(self::toolCall(1, 'apply_import', $arguments)));

        self::assertTrue(self::at($response, 'result.isError'));
        self::assertStringStartsWith('invalid_token: apply_import needs the token', self::toolText($response));
    }
}
