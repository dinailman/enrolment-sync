<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Cli;

use PHPUnit\Framework\TestCase;

final class SyncEntryPointTest extends TestCase
{
    public function testPrintsUsageWhenCalledWithoutArguments(): void
    {
        [$exitCode, $stdout, $stderr] = $this->runSync();

        self::assertSame(0, $exitCode);
        self::assertStringStartsWith('Usage: php bin/sync', $stdout);
        self::assertSame('', $stderr);
    }

    public function testRejectsAnUnknownCommand(): void
    {
        [$exitCode, $stdout, $stderr] = $this->runSync(['nope']);

        self::assertSame(1, $exitCode);
        self::assertSame('', $stdout);
        self::assertStringContainsString('Unknown command: nope', $stderr);
        self::assertStringContainsString('Usage: php bin/sync', $stderr);
    }

    public function testReportsMissingDatabaseSettings(): void
    {
        [$exitCode, $stdout, $stderr] = $this->runSync(['create-schema'], []);

        self::assertSame(1, $exitCode);
        self::assertSame('', $stdout);
        self::assertSame(
            "Error: Missing database settings: DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASSWORD\n",
            $stderr,
        );
    }

    public function testReportsAnUnreachableDatabaseOnOneLine(): void
    {
        [$exitCode, $stdout, $stderr] = $this->runSync(['create-schema'], [
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => '1',
            'DB_NAME' => 'example-name',
            'DB_USER' => 'example-user',
            'DB_PASSWORD' => 'example-password',
        ]);

        self::assertSame(1, $exitCode);
        self::assertSame('', $stdout);
        self::assertMatchesRegularExpression('/\ADatabase error: .*Connection refused.*\n\z/', $stderr);
        self::assertStringNotContainsString('example-password', $stderr);
    }

    /**
     * @param list<string> $args
     * @param array<string, string>|null $environment Null inherits the current environment
     * @return array{int, string, string} Exit code, stdout and stderr
     */
    private function runSync(array $args = [], ?array $environment = null): array
    {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2) . '/bin/sync', ...$args],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            env_vars: $environment,
        );
        self::assertIsResource($process);

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }
}
