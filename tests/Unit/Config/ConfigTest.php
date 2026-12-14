<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Config;

use EnrolmentSync\Config\Config;
use EnrolmentSync\Exception\ConfigurationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    private const array DB = ['DB_HOST' => 'db', 'DB_NAME' => 'sync', 'DB_USER' => 'sync', 'DB_PASSWORD' => 'pw'];

    public function testReadsDatabaseSettingsAndDefaults(): void
    {
        $config = Config::fromEnvironment(self::DB);

        self::assertSame('db', $config->database->host);
        self::assertSame(5432, $config->database->port);
        self::assertSame('pw', $config->database->password);
        self::assertNull($config->appSecret);
        self::assertSame('var', $config->storageDir);
        self::assertSame(10, $config->importLockTimeoutSeconds);
        self::assertSame(1800, $config->previewTokenTtlSeconds);
        self::assertSame(86400, $config->maxFutureSkewSeconds);
    }

    public function testReadsOverrides(): void
    {
        $config = Config::fromEnvironment(self::DB + [
            'DB_PORT' => '6543',
            'APP_SECRET' => 's3cret',
            'STORAGE_DIR' => '/data',
            'IMPORT_LOCK_TIMEOUT' => '0',
            'PREVIEW_TOKEN_TTL' => '60',
            'MAX_FUTURE_SKEW' => '0',
        ]);

        self::assertSame(6543, $config->database->port);
        self::assertSame('s3cret', $config->appSecret);
        self::assertSame('/data', $config->storageDir);
        self::assertSame(0, $config->importLockTimeoutSeconds);
        self::assertSame(60, $config->previewTokenTtlSeconds);
        self::assertSame(0, $config->maxFutureSkewSeconds);
    }

    public function testMissingDatabaseSettingsAreNamed(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('set DB_HOST, DB_USER');

        Config::fromEnvironment(['DB_NAME' => 'sync', 'DB_HOST' => '  ']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function badIntegers(): iterable
    {
        yield 'port not a number' => ['DB_PORT', 'abc'];
        yield 'port zero' => ['DB_PORT', '0'];
        yield 'negative timeout' => ['IMPORT_LOCK_TIMEOUT', '-1'];
        yield 'ttl zero' => ['PREVIEW_TOKEN_TTL', '0'];
        yield 'negative future skew' => ['MAX_FUTURE_SKEW', '-5'];
    }

    #[DataProvider('badIntegers')]
    public function testRejectsBadIntegers(string $name, string $value): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage($name);

        Config::fromEnvironment(self::DB + [$name => $value]);
    }
}
