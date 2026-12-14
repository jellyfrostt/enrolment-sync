<?php

declare(strict_types=1);

namespace EnrolmentSync\Mcp;

/**
 * The tools a StdioServer offers. The server owns the protocol; a ToolSet owns the tools.
 */
interface ToolSet
{
    /**
     * @return list<array<string, mixed>> the MCP Tool definitions for tools/list
     */
    public function definitions(): array;

    /**
     * @param array<mixed> $arguments the call's arguments object
     * @return array<string, mixed> an MCP CallToolResult (content, structuredContent, isError)
     * @throws JsonRpcError for an unknown tool or arguments that do not match the input schema
     */
    public function call(string $name, array $arguments): array;
}
