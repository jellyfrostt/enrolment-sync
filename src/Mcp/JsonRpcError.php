<?php

declare(strict_types=1);

namespace EnrolmentSync\Mcp;

use RuntimeException;

/**
 * A protocol-level failure, answered as a JSON-RPC error object. Business failures (bad file,
 * bad token) are not this: they are tool results with isError, so the model can read them.
 */
final class JsonRpcError extends RuntimeException
{
    public const int PARSE_ERROR = -32700;
    public const int INVALID_REQUEST = -32600;
    public const int METHOD_NOT_FOUND = -32601;
    public const int INVALID_PARAMS = -32602;
    public const int INTERNAL_ERROR = -32603;

    public static function invalidParams(string $message): self
    {
        return new self($message, self::INVALID_PARAMS);
    }
}
