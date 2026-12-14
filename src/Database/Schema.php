<?php

declare(strict_types=1);

namespace EnrolmentSync\Database;

use PDO;

/**
 * The database schema (ARCHITECTURE §7). create() is idempotent.
 */
final class Schema
{
    private const array STATEMENTS = [
        <<<'SQL'
        CREATE TABLE IF NOT EXISTS people (
            id bigserial PRIMARY KEY,
            email text NOT NULL UNIQUE,
            first_name text NOT NULL,
            last_name text NOT NULL,
            source_updated_at timestamptz NOT NULL,
            created_at timestamptz NOT NULL DEFAULT now(),
            updated_at timestamptz NOT NULL DEFAULT now()
        )
        SQL,
        <<<'SQL'
        CREATE TABLE IF NOT EXISTS enrolments (
            id bigserial PRIMARY KEY,
            person_id bigint NOT NULL REFERENCES people (id),
            course_code text NOT NULL,
            role text NOT NULL CHECK (role IN ('student', 'teacher', 'assistant')),
            starts_at timestamptz NOT NULL,
            ends_at timestamptz NOT NULL,
            status text NOT NULL CHECK (status IN ('active', 'suspended')),
            source_updated_at timestamptz NOT NULL,
            created_at timestamptz NOT NULL DEFAULT now(),
            updated_at timestamptz NOT NULL DEFAULT now(),
            UNIQUE (person_id, course_code),
            CHECK (ends_at >= starts_at)
        )
        SQL,
        <<<'SQL'
        CREATE TABLE IF NOT EXISTS import_runs (
            id bigserial PRIMARY KEY,
            started_at timestamptz NOT NULL,
            finished_at timestamptz NOT NULL,
            origin text NOT NULL,
            file_name text NOT NULL,
            file_sha256 text NOT NULL,
            dry_run boolean NOT NULL,
            status text NOT NULL,
            counts jsonb NOT NULL,
            removed integer NOT NULL,
            error text
        )
        SQL,
        <<<'SQL'
        CREATE TABLE IF NOT EXISTS sync_state (
            id integer PRIMARY KEY CHECK (id = 1),
            revision bigint NOT NULL
        )
        SQL,
        'INSERT INTO sync_state (id, revision) VALUES (1, 0) ON CONFLICT (id) DO NOTHING',
    ];

    private const array TABLES = ['people', 'enrolments', 'import_runs', 'sync_state'];

    public function create(PDO $pdo): void
    {
        foreach (self::STATEMENTS as $sql) {
            $pdo->exec($sql);
        }
    }

    /**
     * True when every table exists. A dry run against a database without the schema
     * treats the stored state as empty instead of creating anything.
     */
    public function exists(PDO $pdo): bool
    {
        $checks = implode(' AND ', array_map(
            static fn (string $table): string => sprintf("to_regclass('public.%s') IS NOT NULL", $table),
            self::TABLES,
        ));

        $statement = $pdo->query(sprintf('SELECT (%s)::int', $checks));

        return $statement !== false && (int) $statement->fetchColumn() === 1;
    }
}
