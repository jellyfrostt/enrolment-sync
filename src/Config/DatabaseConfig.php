<?php

declare(strict_types=1);

namespace EnrolmentSync\Config;

final readonly class DatabaseConfig
{
    public function __construct(
        public string $host,
        public int $port,
        public string $name,
        public string $user,
        public string $password,
    ) {
    }

    public function dsn(): string
    {
        return sprintf(
            'pgsql:host=%s;port=%d;dbname=%s;connect_timeout=5;application_name=enrolment-sync',
            $this->host,
            $this->port,
            $this->name,
        );
    }
}
