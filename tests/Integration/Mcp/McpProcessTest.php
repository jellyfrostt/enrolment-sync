<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration\Mcp;

use EnrolmentSync\Tests\Support\IntegrationTestCase;
use EnrolmentSync\Tests\Support\JsonRpcMessages;

/**
 * `php bin/mcp` as a client starts it: a child process spoken to over real stdin/stdout pipes.
 */
final class McpProcessTest extends IntegrationTestCase
{
    use JsonRpcMessages;

    private const string REPOSITORY = __DIR__ . '/../../..';

    /** @var resource|null */
    private $process = null;

    /** @var array<int, resource> */
    private array $pipes = [];

    protected function tearDown(): void
    {
        if ($this->process !== null) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        parent::tearDown();
    }

    public function testInitializeListToolsAndPreviewOverStdio(): void
    {
        $stderr = tmpfile();
        self::assertNotFalse($stderr);
        $this->start(['MCP_FILE_ROOT' => self::REPOSITORY], $stderr);

        $this->send(self::request(1, 'initialize', [
            'protocolVersion' => '2025-06-18',
            'capabilities' => new \stdClass(),
            'clientInfo' => ['name' => 'phpunit', 'version' => '1'],
        ]));
        self::assertSame('2025-06-18', self::at($this->receive(), 'result.protocolVersion'));

        $this->send('{"jsonrpc":"2.0","method":"notifications/initialized"}');
        $this->send(self::request(2, 'tools/list'));
        $tools = self::at($this->receive(), 'result.tools');
        self::assertIsArray($tools);
        self::assertSame(['preview_import', 'apply_import'], array_column($tools, 'name'));

        $this->send(self::toolCall(3, 'preview_import', ['file_path' => 'sample/enrolments_sample.csv']));
        $preview = $this->receive();
        self::assertSame(3, self::at($preview, 'id'));
        self::assertFalse(self::at($preview, 'result.isError'), self::toolText($preview));
        self::assertSame(32, self::at($preview, 'result.structuredContent.counts.actions.create'));

        // End of input ends the server cleanly, with nothing but those three lines on stdout.
        fclose($this->pipes[0]);
        self::assertSame('', stream_get_contents($this->pipes[1]));
        self::assertSame(0, $this->exitCode());
        rewind($stderr);
        self::assertStringContainsString('ready', (string) stream_get_contents($stderr));
    }

    public function testMissingConfigurationIsReportedOnStderrAndStopsTheServer(): void
    {
        $stderr = tmpfile();
        self::assertNotFalse($stderr);
        $this->start(['APP_SECRET' => ''], $stderr);
        fclose($this->pipes[0]);

        self::assertSame('', stream_get_contents($this->pipes[1]));
        self::assertSame(1, $this->exitCode());
        rewind($stderr);
        self::assertStringContainsString('APP_SECRET is not set', (string) stream_get_contents($stderr));
    }

    /**
     * @param array<string, string> $env
     * @param resource $stderr
     */
    private function start(array $env, $stderr): void
    {
        $process = proc_open(
            [PHP_BINARY, self::REPOSITORY . '/bin/mcp'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => $stderr],
            $pipes,
            self::REPOSITORY,
            self::environment($env),
        );
        self::assertNotFalse($process);
        [$this->process, $this->pipes] = [$process, $pipes];
    }

    private function send(string $line): void
    {
        fwrite($this->pipes[0], $line . "\n");
        fflush($this->pipes[0]);
    }

    /**
     * @return array<mixed>
     */
    private function receive(): array
    {
        $read = [$this->pipes[1]];
        $write = $except = null;
        self::assertSame(1, stream_select($read, $write, $except, 10), 'no response within 10 seconds');
        $line = fgets($this->pipes[1]);
        self::assertIsString($line);
        self::assertStringEndsWith("\n", $line);

        return self::decode(rtrim($line, "\n"));
    }

    private function exitCode(): int
    {
        self::assertNotNull($this->process);
        do {
            $status = proc_get_status($this->process);
            usleep(10_000);
        } while ($status['running']);
        proc_close($this->process);
        $this->process = null;

        return $status['exitcode'];
    }
}
