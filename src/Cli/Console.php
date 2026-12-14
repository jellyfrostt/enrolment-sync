<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use EnrolmentSync\Exception\SyncException;
use EnrolmentSync\ServiceFactory;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\ConsoleOutput;
use Throwable;

/**
 * Entry point of bin/sync: runs a command and turns every failure into one line on stderr
 * and the documented exit code (ARCHITECTURE §8). No stack traces.
 */
final class Console
{
    /**
     * @param list<string> $argv
     * @param array<string, string> $env
     */
    public static function run(array $argv, array $env): int
    {
        $services = static fn (): ServiceFactory => ServiceFactory::fromEnvironment($env);
        $application = new Application('enrolment-sync');
        $application->setAutoExit(false);
        $application->setCatchExceptions(false);
        $application->addCommand(new ImportCommand($services));
        $application->addCommand(new CreateSchemaCommand($services));

        $output = new ConsoleOutput();
        try {
            return $application->run(new ArgvInput($argv), $output);
        } catch (Throwable $error) {
            $code = ExitCode::for($error);
            $message = trim((string) preg_replace('/\s+/', ' ', $error->getMessage()));
            if ($code === ExitCode::UNEXPECTED && !$error instanceof SyncException) {
                $message = sprintf('unexpected %s: %s', $error::class, $message);
            }
            $output->getErrorOutput()->writeln('error: ' . $message, ConsoleOutput::OUTPUT_RAW);

            return $code;
        }
    }
}
