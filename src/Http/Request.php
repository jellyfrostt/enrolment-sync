<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

/**
 * The parts of an HTTP request the API uses. Built from PHP's globals in production and
 * directly in tests, so the kernel never reads a superglobal itself.
 */
final readonly class Request
{
    /** The JSON bodies the API accepts are tiny; never read more than this into memory. */
    private const int MAX_BODY_BYTES = 1_048_576;

    /**
     * @param array<array-key, mixed> $query $_GET
     * @param array<array-key, mixed> $files $_FILES
     * @param int $contentLength the Content-Length header (0 when absent)
     */
    public function __construct(
        public string $method,
        public string $path,
        public array $query = [],
        public string $body = '',
        public array $files = [],
        public int $contentLength = 0,
    ) {
    }

    public static function fromGlobals(): self
    {
        $method = is_string($_SERVER['REQUEST_METHOD'] ?? null) ? strtoupper($_SERVER['REQUEST_METHOD']) : 'GET';
        $uri = is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '/';
        $path = parse_url($uri, PHP_URL_PATH);
        $length = $_SERVER['CONTENT_LENGTH'] ?? '';
        // php://input is empty for multipart requests (PHP has already parsed them into $_FILES).
        $body = file_get_contents('php://input', false, null, 0, self::MAX_BODY_BYTES);

        return new self(
            $method,
            is_string($path) && $path !== '' ? $path : '/',
            $_GET,
            $body === false ? '' : $body,
            $_FILES,
            is_numeric($length) ? (int) $length : 0,
        );
    }

    /**
     * A single query parameter; null when absent.
     *
     * @throws HttpException invalid_request when it was sent as an array (?a[]=1)
     */
    public function queryParameter(string $name): ?string
    {
        $value = $this->query[$name] ?? null;
        if ($value !== null && !is_string($value)) {
            throw HttpException::invalidRequest(sprintf('Query parameter "%s" must be a single value.', $name));
        }

        return $value;
    }
}
