<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration\Http;

use EnrolmentSync\Config\Config;
use EnrolmentSync\Http\Kernel;
use EnrolmentSync\Http\Request;
use EnrolmentSync\Http\Response;
use EnrolmentSync\ServiceFactory;
use EnrolmentSync\Tests\Support\IntegrationTestCase;

/**
 * Runs requests through the Kernel in-process, against the test database and a temporary
 * STORAGE_DIR that is removed after each test.
 */
abstract class HttpTestCase extends IntegrationTestCase
{
    protected const string SAMPLE = __DIR__ . '/../../../sample/enrolments_sample.csv';

    protected string $storageDir;

    /** @var resource */
    protected $log;

    /** @var array<string, string> extra environment for the kernel's configuration */
    protected array $env = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->storageDir = sys_get_temp_dir() . '/enrolment-sync-http-' . bin2hex(random_bytes(6));
        mkdir($this->storageDir);
        $log = fopen('php://memory', 'w+b');
        self::assertNotFalse($log);
        $this->log = $log;
    }

    protected function tearDown(): void
    {
        self::removeDirectory($this->storageDir);
        parent::tearDown();
    }

    protected function kernel(): Kernel
    {
        $config = Config::fromEnvironment(self::environment(['STORAGE_DIR' => $this->storageDir, ...$this->env]));

        return new Kernel(fn (): ServiceFactory => new ServiceFactory($config, $this->clock), $this->log);
    }

    /**
     * @param array<string, string> $query
     */
    protected function get(string $path, array $query = []): Response
    {
        return $this->kernel()->handle(new Request('GET', $path, $query));
    }

    protected function post(string $path, string $body = ''): Response
    {
        return $this->kernel()->handle(new Request('POST', $path, body: $body, contentLength: strlen($body)));
    }

    /** POST /api/imports with $bytes as the multipart field "file", as PHP would present it. */
    protected function upload(string $bytes, string $name = 'enrolments.csv'): Response
    {
        $path = $this->temporaryFile($bytes);

        return $this->uploadFile(
            ['name' => $name, 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => strlen($bytes)],
        );
    }

    /**
     * @param array<string, mixed> $file one $_FILES entry
     */
    protected function uploadFile(array $file, int $contentLength = 1000): Response
    {
        return $this->kernel()->handle(
            new Request('POST', '/api/imports', files: ['file' => $file], contentLength: $contentLength),
        );
    }

    /**
     * Uploads the sample and returns its ImportPreview.
     *
     * @return array<string, mixed>
     */
    protected function uploadSample(): array
    {
        $response = $this->upload((string) file_get_contents(self::SAMPLE), 'enrolments_sample.csv');
        self::assertSame(201, $response->status, $response->body());

        return self::json($response);
    }

    /**
     * @param array<string, mixed> $preview
     */
    protected function applyPreview(array $preview, ?string $token = null): Response
    {
        $id = $preview['id'];
        self::assertIsString($id);

        $body = json_encode(['token' => $token ?? $preview['token']], JSON_THROW_ON_ERROR);

        return $this->post('/api/imports/' . $id . '/apply', $body);
    }

    /**
     * @return array<string, mixed>
     */
    protected static function json(Response $response): array
    {
        self::assertSame('application/json; charset=utf-8', $response->headers['Content-Type'] ?? null);
        self::assertSame('nosniff', $response->headers['X-Content-Type-Options'] ?? null);
        $data = json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        /** @var array<string, mixed> */
        return $data;
    }

    protected static function assertError(int $status, string $code, Response $response): void
    {
        self::assertSame($status, $response->status, $response->body());
        $body = self::json($response);
        self::assertSame(['error'], array_keys($body));
        self::assertIsArray($body['error']);
        self::assertSame(['code', 'message'], array_keys($body['error']));
        self::assertSame($code, $body['error']['code']);
        self::assertIsString($body['error']['message']);
        self::assertNotSame('', $body['error']['message']);
    }

    protected static function errorMessage(Response $response): string
    {
        $error = self::json($response)['error'] ?? null;
        self::assertIsArray($error);
        self::assertIsString($error['message'] ?? null);

        return $error['message'];
    }

    protected function logged(): string
    {
        rewind($this->log);

        return (string) stream_get_contents($this->log);
    }

    private static function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? self::removeDirectory($path) : unlink($path);
        }
        rmdir($dir);
    }
}
