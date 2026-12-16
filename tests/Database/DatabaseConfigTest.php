<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Database;

use EnrolmentSync\Database\ConfigurationError;
use EnrolmentSync\Database\DatabaseConfig;
use PHPUnit\Framework\TestCase;

final class DatabaseConfigTest extends TestCase
{
    private const array VALID = [
        'DB_HOST' => 'example-host',
        'DB_PORT' => '5433',
        'DB_NAME' => 'example-name',
        'DB_USER' => 'example-user',
        'DB_PASSWORD' => 'example-password',
    ];

    public function testReadsEverySettingFromTheEnvironment(): void
    {
        $config = DatabaseConfig::fromEnvironment(self::VALID);

        self::assertSame('example-host', $config->host);
        self::assertSame(5433, $config->port);
        self::assertSame('example-name', $config->name);
        self::assertSame('example-user', $config->user);
        self::assertSame('example-password', $config->password);
    }

    public function testNamesEveryMissingSetting(): void
    {
        $this->expectExceptionObject(new ConfigurationError(
            'Missing database settings: DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASSWORD',
        ));

        DatabaseConfig::fromEnvironment([]);
    }

    public function testTreatsAnEmptySettingAsMissing(): void
    {
        $this->expectExceptionObject(new ConfigurationError('Missing database settings: DB_HOST'));

        DatabaseConfig::fromEnvironment(['DB_HOST' => ''] + self::VALID);
    }

    public function testRejectsAPortThatIsNotANumber(): void
    {
        $this->expectExceptionObject(new ConfigurationError('DB_PORT must be a port number, got "abc"'));

        DatabaseConfig::fromEnvironment(['DB_PORT' => 'abc'] + self::VALID);
    }
}
