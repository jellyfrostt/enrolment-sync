<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Mcp;

use EnrolmentSync\Mcp\JsonRpcError;
use EnrolmentSync\Mcp\StdioServer;
use EnrolmentSync\Tests\Support\JsonRpcMessages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The JSON-RPC / MCP protocol layer, with a fake tool set and in-memory streams.
 */
final class StdioServerTest extends TestCase
{
    use JsonRpcMessages;

    /** @var resource */
    private $log;

    private StdioServer $server;

    protected function setUp(): void
    {
        $this->log = self::memoryStream();
        $this->server = new StdioServer(new FakeTools(), $this->log);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function supportedVersions(): iterable
    {
        foreach (StdioServer::PROTOCOL_VERSIONS as $version) {
            yield $version => [$version];
        }
    }

    #[DataProvider('supportedVersions')]
    public function testInitializeEchoesASupportedProtocolVersion(string $version): void
    {
        $line = $this->server->handle(self::request(1, 'initialize', ['protocolVersion' => $version]));

        $response = self::decode($line);

        self::assertSame($version, self::at($response, 'result.protocolVersion'));
    }

    public function testInitializeOffersTheLatestVersionWhenTheClientsIsUnknownOrMissing(): void
    {
        $unknown = self::decode($this->server->handle(
            self::request(1, 'initialize', ['protocolVersion' => '1999-01-01']),
        ));
        $missing = self::decode($this->server->handle(self::request(2, 'initialize')));

        self::assertSame('2025-06-18', self::at($unknown, 'result.protocolVersion'));
        self::assertSame('2025-06-18', self::at($missing, 'result.protocolVersion'));
    }

    public function testInitializeDescribesTheServerAndTellsTheClientToPreviewFirst(): void
    {
        $line = $this->server->handle(self::request(7, 'initialize', ['protocolVersion' => '2025-06-18']));
        $response = self::decode($line);

        self::assertSame(7, self::at($response, 'id'));
        self::assertStringContainsString('"capabilities":{"tools":{}}', (string) $line, 'tools must be an object');
        self::assertSame(
            ['name' => 'enrolment-sync', 'version' => StdioServer::VERSION],
            self::at($response, 'result.serverInfo'),
        );
        $instructions = self::at($response, 'result.instructions');
        self::assertIsString($instructions);
        self::assertStringContainsString('preview_import', $instructions);
    }

    public function testPingAnswersWithAnEmptyObject(): void
    {
        self::assertSame('{"jsonrpc":"2.0","id":"p-1","result":{}}', $this->server->handle(
            '{"jsonrpc":"2.0","id":"p-1","method":"ping"}',
        ));
    }

    public function testToolsAreListedAndCalledThroughTheToolSet(): void
    {
        $list = self::decode($this->server->handle(self::request(1, 'tools/list')));
        $call = self::decode($this->server->handle(self::toolCall(2, 'echo', ['text' => 'hi'])));

        self::assertSame('echo', self::at($list, 'result.tools.0.name'));
        self::assertSame('hi', self::at($call, 'result.content.0.text'));
    }

    public function testAnUnparsableLineIsAParseErrorWithANullId(): void
    {
        $response = self::decode($this->server->handle('{"jsonrpc":"2.0","id":1,"method":'));

        self::assertNull(self::at($response, 'id'));
        self::assertSame(JsonRpcError::PARSE_ERROR, self::at($response, 'error.code'));
    }

    /**
     * @return iterable<string, array{string, int|null}>
     */
    public static function invalidRequests(): iterable
    {
        yield 'not an object' => ['[1, 2]', null];
        yield 'a bare string' => ['"ping"', null];
        yield 'no jsonrpc member' => ['{"id":1,"method":"ping"}', null];
        yield 'wrong jsonrpc version' => ['{"jsonrpc":"1.0","id":1,"method":"ping"}', null];
        yield 'object as id' => ['{"jsonrpc":"2.0","id":{},"method":"ping"}', null];
        yield 'null id' => ['{"jsonrpc":"2.0","id":null,"method":"ping"}', null];
        yield 'method not a string' => ['{"jsonrpc":"2.0","id":3,"method":42}', 3];
        yield 'no method and no result' => ['{"jsonrpc":"2.0","id":4}', null];
    }

    #[DataProvider('invalidRequests')]
    public function testInvalidRequestsAreRejected(string $line, ?int $expectedId): void
    {
        $response = self::decode($this->server->handle($line));

        self::assertSame(JsonRpcError::INVALID_REQUEST, self::at($response, 'error.code'));
        self::assertSame($expectedId, self::at($response, 'id'));
    }

    public function testAnUnknownMethodIsMethodNotFound(): void
    {
        $response = self::decode($this->server->handle(self::request(5, 'resources/list')));

        self::assertSame(5, self::at($response, 'id'));
        self::assertSame(JsonRpcError::METHOD_NOT_FOUND, self::at($response, 'error.code'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function silentMessages(): iterable
    {
        yield 'initialized notification' => ['{"jsonrpc":"2.0","method":"notifications/initialized"}'];
        yield 'unknown notification' => ['{"jsonrpc":"2.0","method":"notifications/whatever","params":{}}'];
        yield 'a response from the client' => ['{"jsonrpc":"2.0","id":9,"result":{}}'];
        yield 'blank line' => ["  \r\n"];
    }

    #[DataProvider('silentMessages')]
    public function testNotificationsAndResponsesGetNoReply(string $line): void
    {
        self::assertNull($this->server->handle($line));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidParams(): iterable
    {
        yield 'params is a string' => ['{"jsonrpc":"2.0","id":1,"method":"tools/list","params":"x"}'];
        yield 'no tool name' => ['{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"arguments":{}}}'];
        yield 'arguments is a list' => [
            '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"echo","arguments":["x"]}}',
        ];
        yield 'tool set rejects the call' => [self::toolCall(1, 'no_such_tool', [])];
    }

    #[DataProvider('invalidParams')]
    public function testInvalidParamsAreRejected(string $line): void
    {
        $response = self::decode($this->server->handle($line));

        self::assertSame(JsonRpcError::INVALID_PARAMS, self::at($response, 'error.code'));
    }

    public function testAnUnexpectedFailureIsAnInternalErrorWithoutDetailsAndIsLogged(): void
    {
        $response = self::decode($this->server->handle(self::toolCall(3, 'explode', [])));

        self::assertSame(3, self::at($response, 'id'));
        self::assertSame(JsonRpcError::INTERNAL_ERROR, self::at($response, 'error.code'));
        self::assertStringNotContainsString('secret detail', json_encode($response, JSON_THROW_ON_ERROR));
        self::assertStringContainsString('secret detail', self::contents($this->log));
    }

    public function testRunAnswersLineByLineAndKeepsGoingAfterBadInput(): void
    {
        $input = self::memoryStream(implode("\n", [
            self::request(1, 'initialize', ['protocolVersion' => '2025-06-18']),
            '{"jsonrpc":"2.0","method":"notifications/initialized"}',
            'this is not json',
            '',
            self::toolCall(2, 'explode', []),
            self::toolCall(3, 'echo', ['text' => "two\nlines"]),
            '{"jsonrpc":"2.0","id":4,"method":"ping"}',
        ]));
        $output = self::memoryStream();

        $this->server->run($input, $output);

        $lines = explode("\n", self::contents($output));
        self::assertSame('', array_pop($lines), 'every message ends with a newline');
        $responses = array_map(self::decode(...), $lines);
        self::assertSame([1, null, 2, 3, 4], array_map(static fn (array $r): mixed => self::at($r, 'id'), $responses));
        self::assertSame(JsonRpcError::PARSE_ERROR, self::at($responses[1], 'error.code'));
        self::assertSame(JsonRpcError::INTERNAL_ERROR, self::at($responses[2], 'error.code'));
        self::assertSame("two\nlines", self::at($responses[3], 'result.content.0.text'));
    }

    /**
     * @return resource
     */
    private static function memoryStream(string $contents = '')
    {
        $stream = fopen('php://memory', 'w+b');
        self::assertNotFalse($stream);
        fwrite($stream, $contents);
        rewind($stream);

        return $stream;
    }

    /**
     * @param resource $stream
     */
    private static function contents($stream): string
    {
        rewind($stream);

        return (string) stream_get_contents($stream);
    }
}
