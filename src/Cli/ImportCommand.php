<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use Closure;
use EnrolmentSync\Import\Origin;
use EnrolmentSync\Report\FanOutSink;
use EnrolmentSync\Report\JsonRowsWriter;
use EnrolmentSync\Report\RejectsCsvWriter;
use EnrolmentSync\Report\TextReportWriter;
use EnrolmentSync\ServiceFactory;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;

/**
 * php bin/sync import --file <csv> [--dry-run] [--format=json|text] [--rejects=<path>]
 *
 * The report is spooled and only copied to stdout (and the rejects file) once the import has
 * succeeded, so a failure never leaves half a report behind; the error goes to stderr.
 */
#[AsCommand(name: 'import', description: 'Preview (--dry-run) or apply an enrolment CSV file')]
final class ImportCommand extends Command
{
    /**
     * @param Closure(): ServiceFactory $services built on first use, so --help works without configuration
     */
    public function __construct(private readonly Closure $services)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('file', null, InputOption::VALUE_REQUIRED, 'CSV file to import')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Classify every row without writing anything')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Report format: text or json', 'text')
            ->addOption('rejects', null, InputOption::VALUE_REQUIRED, 'Also write skipped and conflicting rows here');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $startedAt = hrtime(true);
        $file = self::stringOption($input, 'file');
        if ($file === null) {
            throw new UsageException('The --file option is required: php bin/sync import --file <csv>.');
        }
        $format = self::stringOption($input, 'format');
        if ($format !== 'text' && $format !== 'json') {
            throw new UsageException(sprintf('--format must be "text" or "json", got "%s".', (string) $format));
        }
        $rejectsPath = self::stringOption($input, 'rejects');
        if ($rejectsPath !== null) {
            self::assertWritable($rejectsPath);
        }
        $dryRun = (bool) $input->getOption('dry-run');

        $report = self::spool();
        $rejectsSpool = self::spool();
        $rejects = $rejectsPath === null ? null : new RejectsCsvWriter($rejectsSpool);
        $json = $format === 'json' ? new JsonRowsWriter($report) : null;
        $text = $format === 'text' ? new TextReportWriter($report) : null;
        $sink = new FanOutSink(...array_filter([$json, $text, $rejects]));

        $service = ($this->services)()->importService();
        if ($dryRun) {
            $summary = $service->preview($file, $file, $sink, $sink);
            [$counts, $removals] = [$summary->counts, $summary->removals];
        } else {
            $result = $service->apply($file, $file, Origin::Cli, null, $sink, $sink);
            [$counts, $removals] = [$result->counts, $result->removed];
        }

        $json?->finish();
        $text?->finish(sprintf(
            '%s of %s',
            $dryRun ? 'Dry run (nothing was written)' : 'Import applied',
            $file,
        ), $counts, $removals);
        if ($rejects !== null) {
            $rejects->finish();
            self::copy($rejectsSpool, (string) $rejectsPath);
        }
        rewind($report);
        stream_copy_to_stream($report, self::stdout($output));

        if ($output->isVerbose()) {
            $stderr = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
            $stderr->writeln(sprintf(
                'Peak memory: %.1f MiB, time: %.2f s',
                memory_get_peak_usage(true) / 1_048_576,
                (hrtime(true) - $startedAt) / 1e9,
            ));
        }

        return ExitCode::OK;
    }

    private static function stringOption(InputInterface $input, string $name): ?string
    {
        $value = $input->getOption($name);

        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    private static function assertWritable(string $path): void
    {
        $writable = match (true) {
            is_dir($path) => false,
            file_exists($path) => is_writable($path),
            default => is_dir(dirname($path)) && is_writable(dirname($path)),
        };
        if (!$writable) {
            throw new UsageException(sprintf('Cannot write the rejects file "%s".', $path));
        }
    }

    /**
     * @param resource $spool
     */
    private static function copy($spool, string $path): void
    {
        $target = @fopen($path, 'wb');
        if ($target === false) {
            throw new UsageException(sprintf('Cannot write the rejects file "%s".', $path));
        }
        rewind($spool);
        stream_copy_to_stream($spool, $target);
        fclose($target);
    }

    /**
     * @return resource
     */
    private static function spool()
    {
        $stream = fopen('php://temp/maxmemory:4194304', 'w+b');
        assert($stream !== false);

        return $stream;
    }

    /**
     * @return resource
     */
    private static function stdout(OutputInterface $output)
    {
        if ($output instanceof StreamOutput) {
            return $output->getStream();
        }
        $stream = fopen('php://stdout', 'wb');
        assert($stream !== false);

        return $stream;
    }
}
