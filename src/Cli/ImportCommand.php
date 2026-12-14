<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use Closure;
use EnrolmentSync\Csv\FileProbe;
use EnrolmentSync\Exception\OutputException;
use EnrolmentSync\Import\Origin;
use EnrolmentSync\Report\FanOutSink;
use EnrolmentSync\Report\JsonRowsWriter;
use EnrolmentSync\Report\Output;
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
use Throwable;

/**
 * php bin/sync import --file <csv> [--dry-run] [--format=json|text] [--rejects=<path>]
 *
 * Checks run cheapest first, before anything is imported: arguments (exit 2), the input file
 * (exit 3), the rejects target (opened, exit 2), then the configuration (exit 2).
 *
 * The report is spooled and only copied to stdout (and the rejects file) once the import has
 * succeeded, so a failure never leaves half a report behind; the error goes to stderr. If the
 * rejects file cannot be written after an apply, the import still happened: that is a warning
 * on stderr and exit 0.
 */
#[AsCommand(name: 'import', description: 'Preview (--dry-run) or apply an enrolment CSV file')]
final class ImportCommand extends Command
{
    private const int SPOOL_MEMORY_BYTES = 4_194_304;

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
            ->addOption('file', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'CSV file to import')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Classify every row without writing anything')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Report format: text or json', 'text')
            ->addOption('rejects', null, InputOption::VALUE_REQUIRED, 'Also write skipped and conflicting rows here');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $startedAt = hrtime(true);
        $file = self::fileOption($input);
        $givenFormat = self::stringOption($input, 'format');
        $format = strtolower(trim((string) $givenFormat));
        if ($format !== 'text' && $format !== 'json') {
            throw new UsageException(sprintf('--format must be "text" or "json", got "%s".', (string) $givenFormat));
        }
        $rejectsPath = self::stringOption($input, 'rejects');
        if ($rejectsPath !== null && self::canonicalPath($rejectsPath) === self::canonicalPath($file)) {
            throw new UsageException(sprintf('--rejects "%s" is the input file; choose another path.', $rejectsPath));
        }
        $dryRun = (bool) $input->getOption('dry-run');

        fclose(FileProbe::openForReading($file)); // missing or unreadable: exit 3, whatever the configuration
        $rejectsTarget = $rejectsPath === null ? null : RejectsTarget::open($rejectsPath);

        $report = Output::spool(self::SPOOL_MEMORY_BYTES);
        $rejectsSpool = Output::spool(self::SPOOL_MEMORY_BYTES);
        $rejects = $rejectsTarget === null ? null : new RejectsCsvWriter($rejectsSpool);
        $json = $format === 'json' ? new JsonRowsWriter($report) : null;
        $text = $format === 'text' ? new TextReportWriter($report) : null;
        $sink = new FanOutSink(...array_filter([$json, $text, $rejects]));

        try {
            $service = ($this->services)()->importService();
            if ($dryRun) {
                $summary = $service->preview($file, $file, Origin::Cli, $sink, $sink);
                [$counts, $removals, $refusal] = [$summary->counts, $summary->removals, $summary->applyRefusal];
            } else {
                $result = $service->apply($file, $file, Origin::Cli, null, $sink, $sink);
                [$counts, $removals, $refusal] = [$result->counts, $result->removed, null];
            }
        } catch (Throwable $error) {
            $rejectsTarget?->discard();
            throw $error;
        }

        $json?->finish();
        $text?->finish(sprintf(
            '%s of %s',
            $dryRun ? 'Dry run (nothing was written)' : 'Import applied',
            $file,
        ), $counts, $removals, $refusal);
        if ($rejects !== null) {
            $rejects->finish();
            try {
                $rejectsTarget->replaceWith($rejectsSpool);
            } catch (OutputException) {
                self::stderr($output)->writeln(sprintf(
                    'warning: %s, but the rejects file "%s" could not be written (is the disk full?).',
                    $dryRun ? 'the dry run finished' : 'the import was applied',
                    $rejectsPath,
                ), OutputInterface::OUTPUT_RAW);
            }
        }
        Output::copy($report, self::stdout($output));

        if ($output->isVerbose()) {
            self::stderr($output)->writeln(sprintf(
                'Peak memory: %.1f MiB, time: %.2f s',
                memory_get_peak_usage(true) / 1_048_576,
                (hrtime(true) - $startedAt) / 1e9,
            ));
        }

        return ExitCode::OK;
    }

    private static function fileOption(InputInterface $input): string
    {
        $files = $input->getOption('file');
        $files = is_array($files) ? $files : [];
        if (count($files) > 1) {
            throw new UsageException('--file was given more than once; import one file at a time.');
        }
        $file = $files[0] ?? null;
        if (!is_string($file) || trim($file) === '') {
            throw new UsageException('The --file option is required: php bin/sync import --file <csv>.');
        }

        return $file;
    }

    private static function stringOption(InputInterface $input, string $name): ?string
    {
        $value = $input->getOption($name);

        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    /**
     * realpath(), also for a file that does not exist yet: then its directory is resolved.
     * So "x.csv", "./x.csv" and "dir/../x.csv" are the same path.
     */
    private static function canonicalPath(string $path): string
    {
        $real = realpath($path);
        if ($real !== false) {
            return $real;
        }
        $directory = realpath(dirname($path));

        return ($directory === false ? dirname($path) : $directory) . DIRECTORY_SEPARATOR . basename($path);
    }

    private static function stderr(OutputInterface $output): OutputInterface
    {
        return $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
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
