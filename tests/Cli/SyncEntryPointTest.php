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
        [$exitCode, $stdout, $stderr] = $this->runSync('nope');

        self::assertSame(1, $exitCode);
        self::assertSame('', $stdout);
        self::assertStringContainsString('Unknown command: nope', $stderr);
        self::assertStringContainsString('Usage: php bin/sync', $stderr);
    }

    /**
     * @return array{int, string, string} Exit code, stdout and stderr
     */
    private function runSync(string ...$args): array
    {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2) . '/bin/sync', ...$args],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }
}
