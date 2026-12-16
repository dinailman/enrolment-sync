<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Cli;

use EnrolmentSync\Tests\Support\SyncProcess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SyncEntryPointTest extends TestCase
{
    public function testPrintsUsageWhenCalledWithoutArguments(): void
    {
        $sync = SyncProcess::run();

        self::assertSame(0, $sync->exitCode);
        self::assertStringStartsWith('Usage: php bin/sync', $sync->stdout);
        self::assertSame('', $sync->stderr);
    }

    public function testPrintsUsageWhenAskedForHelpWithACommand(): void
    {
        $sync = SyncProcess::run(['create-schema', '--help'], []);

        self::assertSame(0, $sync->exitCode);
        self::assertStringStartsWith('Usage: php bin/sync', $sync->stdout);
    }

    /**
     * @param list<string> $args
     */
    #[DataProvider('invalidArguments')]
    public function testRejectsInvalidArguments(array $args, string $message): void
    {
        $sync = SyncProcess::run($args, []);

        self::assertSame(1, $sync->exitCode);
        self::assertSame('', $sync->stdout);
        self::assertStringStartsWith("{$message}\n\nUsage: php bin/sync", $sync->stderr);
    }

    /**
     * @return iterable<array{list<string>, string}>
     */
    public static function invalidArguments(): iterable
    {
        yield [['nope'], 'Unknown command: nope'];
        yield [['create-schema', 'now'], 'Unexpected argument: now'];
        yield [['import'], '--file is required'];
        yield [['import', '--dry-run'], '--file is required'];
        yield [['import', '--file'], '--file needs a value'];
        yield [['import', '--file='], '--file needs a value'];
        yield [['import', '--file', '--dry-run'], '--file needs a value'];
        yield [['import', '--file', 'a.csv', '--file=b.csv'], '--file was given more than once'];
        yield [['import', 'a.csv'], 'Unexpected argument: a.csv'];
        yield [['import', '--file', 'a.csv', '--dryrun'], 'Unknown option: --dryrun'];
        yield [['import', '--file', 'a.csv', '--dry-run=no'], "--dry-run doesn't take a value"];
        yield [['import', '--file', 'a.csv', '--format', 'xml'], 'Unknown format: xml'];
        yield [['import', '--file', 'a.csv'], "Applying an import isn't built yet. Use --dry-run."];
    }

    public function testReportsMissingDatabaseSettings(): void
    {
        $sync = SyncProcess::run(['create-schema'], []);

        self::assertSame(1, $sync->exitCode);
        self::assertSame('', $sync->stdout);
        self::assertSame(
            "Error: Missing database settings: DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASSWORD\n",
            $sync->stderr,
        );
    }

    public function testReportsAnUnreachableDatabaseOnOneLine(): void
    {
        $sync = SyncProcess::run(['create-schema'], [
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => '1',
            'DB_NAME' => 'example-name',
            'DB_USER' => 'example-user',
            'DB_PASSWORD' => 'example-password',
        ]);

        self::assertSame(1, $sync->exitCode);
        self::assertSame('', $sync->stdout);
        self::assertMatchesRegularExpression('/\ADatabase error: .*Connection refused.*\n\z/', $sync->stderr);
        self::assertStringNotContainsString('example-password', $sync->stderr);
    }
}
