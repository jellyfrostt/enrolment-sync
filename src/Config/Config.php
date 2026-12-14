<?php

declare(strict_types=1);

namespace EnrolmentSync\Config;

use EnrolmentSync\Exception\ConfigurationException;

/**
 * All settings, read from environment variables (ARCHITECTURE §11). Nothing is hard-coded:
 * missing database settings are an error, the rest have documented defaults.
 */
final readonly class Config
{
    public function __construct(
        public DatabaseConfig $database,
        /** Secret for preview tokens; null means tokens cannot be issued or checked. */
        public ?string $appSecret,
        public string $storageDir,
        public int $importLockTimeoutSeconds,
        public int $previewTokenTtlSeconds,
        /** How far source_updated_at may lie after the import's start (clock skew allowance). */
        public int $maxFutureSkewSeconds,
    ) {
    }

    /**
     * @param array<string, string> $env usually getenv()
     */
    public static function fromEnvironment(array $env): self
    {
        $value = static fn (string $name): string => trim($env[$name] ?? '');

        $missing = array_values(array_filter(
            ['DB_HOST', 'DB_NAME', 'DB_USER'],
            static fn (string $name): bool => $value($name) === '',
        ));
        if ($missing !== []) {
            throw new ConfigurationException(sprintf(
                'Database is not configured: set %s (see .env.example).',
                implode(', ', $missing),
            ));
        }

        $secret = $value('APP_SECRET');

        return new self(
            new DatabaseConfig(
                $value('DB_HOST'),
                self::integer($env, 'DB_PORT', 5432, 1),
                $value('DB_NAME'),
                $value('DB_USER'),
                $env['DB_PASSWORD'] ?? '',
            ),
            $secret === '' ? null : $secret,
            $value('STORAGE_DIR') === '' ? 'var' : $value('STORAGE_DIR'),
            self::integer($env, 'IMPORT_LOCK_TIMEOUT', 10, 0),
            self::integer($env, 'PREVIEW_TOKEN_TTL', 1800, 1),
            self::integer($env, 'MAX_FUTURE_SKEW', 86400, 0),
        );
    }

    /**
     * @param array<string, string> $env
     */
    private static function integer(array $env, string $name, int $default, int $min): int
    {
        $raw = trim($env[$name] ?? '');
        if ($raw === '') {
            return $default;
        }
        if (preg_match('/^\d+$/', $raw) !== 1 || (int) $raw < $min) {
            throw new ConfigurationException(sprintf('%s must be an integer >= %d, got "%s".', $name, $min, $raw));
        }

        return (int) $raw;
    }
}
