<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use Closure;
use EnrolmentSync\ServiceFactory;
use PDO;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'create-schema', description: 'Create the database tables (safe to run again)')]
final class CreateSchemaCommand extends Command
{
    /**
     * @param Closure(): ServiceFactory $services
     */
    public function __construct(private readonly Closure $services)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $services = ($this->services)();
        $schema = $services->schema();
        $services->database()->transaction(static fn (PDO $pdo) => $schema->create($pdo));
        $output->writeln('Schema is up to date.');

        return ExitCode::OK;
    }
}
