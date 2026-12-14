<?php

declare(strict_types=1);

namespace EnrolmentSync\Mcp;

use JsonException;
use stdClass;
use Throwable;

/**
 * A minimal MCP server over stdio (ARCHITECTURE §10): newline-delimited JSON-RPC 2.0, one
 * message per line. It never stops on bad input; every request gets exactly one response and
 * notifications get none. Only protocol messages go to $output; logs go to $log.
 */
final class StdioServer
{
    public const string NAME = 'enrolment-sync';
    public const string VERSION = '1.0.0';

    /** Newest first: a client asking for an unknown version is offered the first. */
    public const array PROTOCOL_VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05'];

    private const string INSTRUCTIONS = 'Imports enrolment CSV files into the database. Always call preview_import'
        . ' first and show the user what will change. apply_import only accepts the token from that preview,'
        . ' and only while the file and the database are unchanged and the token has not expired.';

    private const int JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        | JSON_INVALID_UTF8_SUBSTITUTE;

    /**
     * @param resource $log
     */
    public function __construct(
        private readonly ToolSet $tools,
        private $log,
    ) {
    }

    /**
     * Serves until $input reaches end of file.
     *
     * @param resource $input
     * @param resource $output
     */
    public function run($input, $output): void
    {
        while (($line = fgets($input)) !== false) {
            $response = $this->handle($line);
            if ($response !== null) {
                fwrite($output, $response . "\n");
                fflush($output);
            }
        }
    }

    /**
     * One incoming line in, at most one outgoing line (without the newline) out.
     */
    public function handle(string $line): ?string
    {
        if (trim($line) === '') {
            return null;
        }
        try {
            $message = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return self::encode(self::error(null, JsonRpcError::PARSE_ERROR, 'Parse error: a line is not valid JSON.'));
        }
        $response = $this->dispatch($message);

        return $response === null ? null : self::encode($response);
    }

    /**
     * @return array<string, mixed>|null the response, or null when nothing may be sent back
     */
    private function dispatch(mixed $message): ?array
    {
        if (!is_array($message) || ($message['jsonrpc'] ?? null) !== '2.0') {
            return self::error(null, JsonRpcError::INVALID_REQUEST, 'Invalid request: expected a JSON-RPC 2.0 object.');
        }
        if (!array_key_exists('method', $message)) {
            // A response to a request we never send; anything else without a method is invalid.
            $isResponse = array_key_exists('result', $message) || array_key_exists('error', $message);

            return $isResponse ? null : self::error(null, JsonRpcError::INVALID_REQUEST, 'Invalid request: no method.');
        }
        if (!array_key_exists('id', $message)) {
            // A notification (e.g. notifications/initialized): there is nothing we need to do.
            return null;
        }
        $id = $message['id'];
        if (!is_int($id) && !is_string($id)) {
            return self::error(null, JsonRpcError::INVALID_REQUEST, 'Invalid request: id must be a string or integer.');
        }
        $method = $message['method'];
        $params = $message['params'] ?? [];
        if (!is_string($method)) {
            return self::error($id, JsonRpcError::INVALID_REQUEST, 'Invalid request: method must be a string.');
        }

        try {
            if (!is_array($params)) {
                throw JsonRpcError::invalidParams('params must be an object.');
            }
            $result = match ($method) {
                'initialize' => $this->initialize($params),
                'ping' => new stdClass(),
                'tools/list' => ['tools' => $this->tools->definitions()],
                'tools/call' => $this->callTool($params),
                default => throw new JsonRpcError('Method not found: ' . $method, JsonRpcError::METHOD_NOT_FOUND),
            };
        } catch (JsonRpcError $e) {
            return self::error($id, $e->getCode(), $e->getMessage());
        } catch (Throwable $e) {
            $this->log(sprintf('internal error in %s: %s', $method, $e));

            return self::error($id, JsonRpcError::INTERNAL_ERROR, 'Internal error. The server log has the details.');
        }

        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /**
     * @param array<mixed> $params
     * @return array<string, mixed>
     */
    private function initialize(array $params): array
    {
        $requested = $params['protocolVersion'] ?? null;

        return [
            'protocolVersion' => in_array($requested, self::PROTOCOL_VERSIONS, true)
                ? $requested
                : self::PROTOCOL_VERSIONS[0],
            'capabilities' => ['tools' => new stdClass()],
            'serverInfo' => ['name' => self::NAME, 'version' => self::VERSION],
            'instructions' => self::INSTRUCTIONS,
        ];
    }

    /**
     * @param array<mixed> $params
     * @return array<string, mixed>
     */
    private function callTool(array $params): array
    {
        $name = $params['name'] ?? null;
        $arguments = $params['arguments'] ?? [];
        if (!is_string($name)) {
            throw JsonRpcError::invalidParams('tools/call needs a tool name.');
        }
        if (!is_array($arguments) || ($arguments !== [] && array_is_list($arguments))) {
            throw JsonRpcError::invalidParams('arguments must be an object.');
        }
        $result = $this->tools->call($name, $arguments);
        $this->log(sprintf('%s: %s', $name, ($result['isError'] ?? false) === true ? 'refused' : 'ok'));

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private static function error(int|string|null $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }

    /**
     * @param array<string, mixed> $message
     */
    private static function encode(array $message): string
    {
        // Without JSON_PRETTY_PRINT, newlines inside strings are escaped: one message, one line.
        return json_encode($message, self::JSON_FLAGS);
    }

    private function log(string $message): void
    {
        fwrite($this->log, '[' . self::NAME . ' mcp] ' . $message . "\n");
    }
}
