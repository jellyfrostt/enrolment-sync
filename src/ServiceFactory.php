<?php

declare(strict_types=1);

namespace EnrolmentSync;

use EnrolmentSync\Clock\Clock;
use EnrolmentSync\Clock\SystemClock;
use EnrolmentSync\Config\Config;
use EnrolmentSync\Database\Database;
use EnrolmentSync\Database\Schema;
use EnrolmentSync\Exception\ConfigurationException;
use EnrolmentSync\Import\ImportService;
use EnrolmentSync\Import\PreviewTokens;

/**
 * Composition root: builds the object graph from configuration, so the CLI, HTTP and MCP
 * adapters never wire PDO or services themselves. The database connection opens lazily.
 */
final class ServiceFactory
{
    private ?Database $database = null;

    public function __construct(
        public readonly Config $config,
        private readonly Clock $clock = new SystemClock(),
    ) {
    }

    /**
     * @param array<string, string>|null $env defaults to the process environment
     * @throws ConfigurationException
     */
    public static function fromEnvironment(?array $env = null): self
    {
        return new self(Config::fromEnvironment($env ?? getenv()));
    }

    public function database(): Database
    {
        return $this->database ??= new Database($this->config->database);
    }

    public function schema(): Schema
    {
        return new Schema();
    }

    public function clock(): Clock
    {
        return $this->clock;
    }

    public function importService(): ImportService
    {
        return new ImportService(
            $this->database(),
            $this->schema(),
            new PreviewTokens($this->config->appSecret, $this->config->previewTokenTtlSeconds, $this->clock),
            $this->clock,
            $this->config->importLockTimeoutSeconds,
            $this->config->maxFutureSkewSeconds,
        );
    }
}
