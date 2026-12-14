<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration\Http;

use EnrolmentSync\Import\ImportService;
use EnrolmentSync\Tests\Support\CliProcess;
use EnrolmentSync\Tests\Support\EnrolmentCsvGenerator;
use EnrolmentSync\Tests\Support\IntegrationTestCase;
use RuntimeException;

/**
 * The real thing: public/index.php under `php -S` in a subprocess, spoken to with curl
 * (real multipart upload, real headers, several requests at once).
 */
final class ServerSmokeTest extends IntegrationTestCase
{
    private const string SAMPLE = __DIR__ . '/../../../sample/enrolments_sample.csv';
    /** Enough rows to need several seconds of CPU time for the preview, and again for the apply. */
    private const int LONG_IMPORT_ROWS = 10_000;

    /** @var resource|null */
    private $server;

    /** @var resource */
    private $serverLog;

    private string $baseUrl;
    private string $storageDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storageDir = sys_get_temp_dir() . '/enrolment-sync-smoke-' . bin2hex(random_bytes(6));
    }

    /**
     * Each test starts its own server, so a test can pass ini settings such as the time limit.
     *
     * @param list<string> $phpOptions e.g. ['-d', 'max_execution_time=1']
     */
    private function startServer(array $phpOptions = []): void
    {
        $port = self::freePort();
        $this->baseUrl = 'http://127.0.0.1:' . $port;
        $log = tmpfile();
        self::assertNotFalse($log);
        $this->serverLog = $log;
        $root = dirname(__DIR__, 3);
        $server = proc_open(
            [PHP_BINARY, ...$phpOptions, '-S', '127.0.0.1:' . $port, '-t', "$root/public", "$root/public/index.php"],
            [0 => ['pipe', 'r'], 1 => $log, 2 => $log],
            $pipes,
            $root,
            self::environment(['STORAGE_DIR' => $this->storageDir, 'PHP_CLI_SERVER_WORKERS' => '4']),
        );
        if ($server === false) {
            throw new RuntimeException('Cannot start php -S.');
        }
        $this->server = $server;
        $this->waitUntilListening();
    }

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        exec('rm -rf ' . escapeshellarg($this->storageDir));
        parent::tearDown();
    }

    public function testUploadPreviewDownloadAndApplyOverRealHttp(): void
    {
        $this->startServer();
        [$status, $headers, $body] = $this->curl(['-F', 'file=@' . self::SAMPLE . ';type=text/csv', '/api/imports']);
        self::assertSame(201, $status, $body);
        self::assertStringContainsString('content-type: application/json; charset=utf-8', $headers);
        self::assertStringContainsString('x-content-type-options: nosniff', $headers);
        $preview = self::decode($body);
        self::assertSame('enrolments_sample.csv', $preview['file_name']);
        self::assertSame(36, $preview['total_rows']);
        self::assertIsString($preview['id']);
        self::assertIsString($preview['token']);
        $id = $preview['id'];

        [$status, , $body] = $this->curl(["/api/imports/$id/rows?action=conflict&q=user15%40example.com"]);
        self::assertSame(200, $status, $body);
        self::assertSame(2, self::decode($body)['total']);

        [$status, $headers, $body] = $this->curl(["/api/imports/$id/rejects.csv"]);
        self::assertSame(200, $status);
        self::assertStringContainsString('content-disposition: attachment; filename="rejects.csv"', $headers);
        self::assertSame(5, substr_count($body, "\r\n"));

        [$status, , $body] = $this->curl([
            '-H', 'Content-Type: application/json', '--data-binary', self::tokenBody($preview),
            "/api/imports/$id/apply",
        ]);
        self::assertSame(200, $status, $body);
        self::assertSame(32, $this->intScalar('SELECT count(*) FROM enrolments'));

        [$status, , $body] = $this->curl(['/not-the-api']);
        self::assertSame(404, $status);
        self::assertSame('not_found', self::errorCode($body));

        $log = $this->serverLog();
        self::assertMatchesRegularExpression(
            '#\{"time":"[^"]+","method":"POST","path":"/api/imports/' . $id . '/apply","status":200,"ms":[0-9.]+\}#',
            $log,
        );
        self::assertStringNotContainsString('user15', $log, 'the access log carries no personal data');
    }

    /**
     * Two applies of one preview at the same time: exactly one runs. The file is already stored,
     * so applying it changes nothing and bumps no revision: without the API's per-import lock
     * the core would let both through (its token check passes twice).
     */
    public function testSimultaneousAppliesOfOnePreviewRunOnce(): void
    {
        $this->startServer();
        $cli = self::runCli(['import', '--file', self::SAMPLE]);
        self::assertSame(0, $cli->exitCode, $cli->stderr);
        [, , $body] = $this->curl(['-F', 'file=@' . self::SAMPLE, '/api/imports']);
        $preview = self::decode($body);
        self::assertIsString($preview['id']);
        $apply = [
            '-H', 'Content-Type: application/json', '--data-binary', self::tokenBody($preview),
            '/api/imports/' . $preview['id'] . '/apply',
        ];

        // Hold the import lock so both requests are in flight before either can finish.
        $this->pdo()->exec('SELECT pg_advisory_lock(' . ImportService::LOCK_KEY . ')');
        $first = $this->startCurl($apply);
        $second = $this->startCurl($apply);
        usleep(1_000_000);
        $this->pdo()->exec('SELECT pg_advisory_unlock(' . ImportService::LOCK_KEY . ')');
        $responses = [self::parse($first->wait()->stdout), self::parse($second->wait()->stdout)];

        $outcomes = array_map(
            static fn (array $r): string => $r[0] . ' ' . (self::errorCode($r[2]) ?? 'ok'),
            $responses,
        );
        sort($outcomes);
        self::assertSame(['200 ok', '409 already_applied'], $outcomes);
        self::assertSame(1, $this->intScalar("SELECT count(*) FROM import_runs WHERE origin = 'api'"));
    }

    /**
     * `php -S` ends a request after max_execution_time seconds of CPU time (30 unless set), far
     * less than a 200,000-row preview or apply needs on a slow host. Under a 1-second limit, a
     * file that takes several seconds must still preview and apply.
     */
    public function testAnImportMayRunLongerThanTheExecutionTimeLimit(): void
    {
        $this->startServer(['-d', 'max_execution_time=1']);
        $file = $this->temporaryFile('');
        $out = fopen($file, 'wb');
        self::assertNotFalse($out);
        (new EnrolmentCsvGenerator())->write($out, self::LONG_IMPORT_ROWS, false, 1);
        fclose($out);

        [$status, $headers, $body] = $this->curl(['--max-time', '600', '-F', 'file=@' . $file, '/api/imports']);
        self::assertSame(201, $status, $body);
        self::assertStringContainsString('content-type: application/json; charset=utf-8', $headers);
        $preview = self::decode($body);
        self::assertSame(self::LONG_IMPORT_ROWS, $preview['total_rows']);
        self::assertIsString($preview['id']);

        [$status, , $body] = $this->curl([
            '--max-time', '600', '-H', 'Content-Type: application/json', '--data-binary', self::tokenBody($preview),
            '/api/imports/' . $preview['id'] . '/apply',
        ]);
        self::assertSame(200, $status, $body);
        self::assertSame(self::LONG_IMPORT_ROWS, $this->intScalar('SELECT count(*) FROM enrolments'));
    }

    /**
     * A fatal error (here: memory exhausted while the services are built) skips every catch
     * block. The client must still get the §9 JSON 500, never PHP's error text, even with
     * display_errors on; the details go to the server log.
     */
    public function testAFatalErrorIsAJsonInternalError(): void
    {
        // Loaded before Composer's autoloader, so the front controller gets this ServiceFactory.
        $prepend = $this->temporaryFile(<<<'PHP'
            <?php
            namespace EnrolmentSync;

            final class ServiceFactory
            {
                public static function fromEnvironment(): never
                {
                    $blocks = [];
                    while (true) {
                        $blocks[] = str_repeat('x', 1 << 20);
                    }
                }
            }
            PHP, '.php');
        $this->startServer(['-d', 'auto_prepend_file=' . $prepend, '-d', 'display_errors=1', '-d', 'html_errors=1']);

        [$status, $headers, $body] = $this->curl(['/api/health']);

        self::assertSame(500, $status, $body);
        self::assertStringContainsString('content-type: application/json; charset=utf-8', $headers);
        self::assertSame(
            ['error' => ['code' => 'internal_error', 'message' => 'An unexpected error occurred.']],
            self::decode($body),
        );
        $log = $this->serverLog();
        self::assertStringContainsString('Allowed memory size', $log, 'the details go to the server log');
        self::assertMatchesRegularExpression('#"path":"/api/health","status":500,#', $log);
    }

    /**
     * @param list<string> $arguments curl arguments; the last one is the path
     * @return array{int, string, string} status, lower-cased headers, body
     */
    private function curl(array $arguments): array
    {
        $result = $this->startCurl($arguments)->wait();
        self::assertSame(0, $result->exitCode, $result->stderr);

        return self::parse($result->stdout);
    }

    /**
     * @param list<string> $arguments
     */
    private function startCurl(array $arguments): CliProcess
    {
        $path = array_pop($arguments);

        return new CliProcess(['curl', '-sS', '-i', '--max-time', '30', ...$arguments, $this->baseUrl . $path], []);
    }

    /**
     * @return array{int, string, string}
     */
    private static function parse(string $response): array
    {
        [$head, $body] = explode("\r\n\r\n", $response, 2) + ['', ''];
        preg_match('#^HTTP/\S+ (\d{3})#', $head, $m);

        return [(int) ($m[1] ?? 0), strtolower($head), $body];
    }

    /**
     * @return array<string, mixed>
     */
    private static function decode(string $json): array
    {
        $data = json_decode($json, true);
        self::assertIsArray($data, $json);

        /** @var array<string, mixed> */
        return $data;
    }

    private static function errorCode(string $body): ?string
    {
        $error = self::decode($body)['error'] ?? null;

        return is_array($error) && is_string($error['code'] ?? null) ? $error['code'] : null;
    }

    /**
     * @param array<string, mixed> $preview
     */
    private static function tokenBody(array $preview): string
    {
        return json_encode(['token' => $preview['token']], JSON_THROW_ON_ERROR);
    }

    private function serverLog(): string
    {
        rewind($this->serverLog);

        return (string) stream_get_contents($this->serverLog);
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, strrpos($name, ':') + 1);
    }

    private function waitUntilListening(): void
    {
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            $socket = @stream_socket_client(str_replace('http', 'tcp', $this->baseUrl), timeout: 0.2);
            if ($socket !== false) {
                fclose($socket);

                return;
            }
            usleep(50_000);
        }
        throw new RuntimeException('php -S did not start: ' . $this->serverLog());
    }
}
