<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

/**
 * An HTTP response: status, headers and either a string body or a file streamed from disk.
 */
final readonly class Response
{
    private const array COMMON_HEADERS = ['X-Content-Type-Options' => 'nosniff'];

    /**
     * @param array<string, string> $headers
     */
    private function __construct(
        public int $status,
        public array $headers,
        private string $body,
        private ?string $file,
    ) {
    }

    /**
     * @param array<string, string> $headers
     */
    public static function json(int $status, mixed $data, array $headers = []): self
    {
        $body = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return new self(
            $status,
            ['Content-Type' => 'application/json; charset=utf-8', ...$headers, ...self::COMMON_HEADERS],
            $body,
            null,
        );
    }

    /** The §9 error body: {"error":{"code":"...","message":"..."}}. */
    public static function error(int $status, string $code, string $message): self
    {
        return self::json($status, ['error' => ['code' => $code, 'message' => $message]]);
    }

    /**
     * A file sent in chunks, never loaded into memory.
     *
     * @param array<string, string> $headers
     */
    public static function file(string $path, array $headers): self
    {
        return new self(
            200,
            [...$headers, 'Content-Length' => (string) filesize($path), ...self::COMMON_HEADERS],
            '',
            $path,
        );
    }

    /** The body as a string (for tests and logs; send() streams files instead). */
    public function body(): string
    {
        return $this->file === null ? $this->body : (string) file_get_contents($this->file);
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }
        if ($this->file === null) {
            echo $this->body;
        } else {
            readfile($this->file);
        }
    }
}
