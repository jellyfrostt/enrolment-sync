<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

use PHPUnit\Framework\Assert;
use stdClass;

/**
 * Builds JSON-RPC request lines and reads values out of decoded responses, for the MCP tests.
 */
trait JsonRpcMessages
{
    /**
     * @param array<string, mixed> $params
     */
    protected static function request(int $id, string $method, array $params = []): string
    {
        return json_encode(
            ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params ?: new stdClass()],
            JSON_THROW_ON_ERROR,
        );
    }

    /**
     * @param array<string, mixed> $arguments
     */
    protected static function toolCall(int $id, string $tool, array $arguments): string
    {
        return self::request($id, 'tools/call', ['name' => $tool, 'arguments' => $arguments ?: new stdClass()]);
    }

    /**
     * @return array<mixed>
     */
    protected static function decode(?string $line): array
    {
        Assert::assertNotNull($line, 'expected a response');
        Assert::assertStringNotContainsString("\n", $line, 'a message must fit on one line');
        $message = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        Assert::assertIsArray($message);

        return $message;
    }

    /**
     * The value at a dotted path, e.g. "result.structuredContent.counts.actions.create".
     */
    protected static function at(mixed $value, string $path): mixed
    {
        foreach (explode('.', $path) as $key) {
            Assert::assertIsArray($value, sprintf('"%s" is not reachable', $path));
            Assert::assertArrayHasKey($key, $value, sprintf('"%s" is not reachable', $path));
            $value = $value[$key];
        }

        return $value;
    }

    /**
     * @param array<mixed> $response a tools/call response
     */
    protected static function toolText(array $response): string
    {
        $text = self::at($response, 'result.content.0.text');
        Assert::assertIsString($text);

        return $text;
    }
}
