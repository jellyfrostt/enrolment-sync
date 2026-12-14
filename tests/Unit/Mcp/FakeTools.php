<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Mcp;

use EnrolmentSync\Mcp\JsonRpcError;
use EnrolmentSync\Mcp\ToolSet;
use LogicException;

/**
 * "echo" returns its text argument; "explode" fails the way a bug would.
 */
final class FakeTools implements ToolSet
{
    public function definitions(): array
    {
        return [['name' => 'echo', 'inputSchema' => ['type' => 'object']]];
    }

    public function call(string $name, array $arguments): array
    {
        return match ($name) {
            'echo' => ['content' => [['type' => 'text', 'text' => $arguments['text'] ?? '']], 'isError' => false],
            'explode' => throw new LogicException('secret detail'),
            default => throw JsonRpcError::invalidParams('Unknown tool.'),
        };
    }
}
