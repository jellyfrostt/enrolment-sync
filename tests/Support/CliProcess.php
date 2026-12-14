<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

use RuntimeException;

/**
 * A running `php bin/sync` process. stdout and stderr go to temporary files, so two
 * processes can run at the same time without blocking on full pipes.
 */
final class CliProcess
{
    /** @var resource */
    private $process;

    /** @var resource */
    private $stdout;

    /** @var resource */
    private $stderr;

    /**
     * @param list<string> $command
     * @param array<string, string> $env
     */
    public function __construct(array $command, array $env)
    {
        $stdout = tmpfile();
        $stderr = tmpfile();
        if ($stdout === false || $stderr === false) {
            throw new RuntimeException('Cannot create temporary files.');
        }
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => $stdout, 2 => $stderr], $pipes, null, $env);
        if ($process === false) {
            throw new RuntimeException('Cannot start ' . implode(' ', $command));
        }
        fclose($pipes[0]);
        [$this->process, $this->stdout, $this->stderr] = [$process, $stdout, $stderr];
    }

    public function wait(): CliResult
    {
        do {
            $status = proc_get_status($this->process);
            if ($status['running']) {
                usleep(20_000);
            }
        } while ($status['running']);
        proc_close($this->process);

        return new CliResult($status['exitcode'], self::read($this->stdout), self::read($this->stderr));
    }

    /**
     * @param resource $file
     */
    private static function read($file): string
    {
        rewind($file);
        $contents = (string) stream_get_contents($file);
        fclose($file);

        return $contents;
    }
}
