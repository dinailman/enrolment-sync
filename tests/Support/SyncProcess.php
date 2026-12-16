<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

use RuntimeException;

/**
 * The result of running the real bin/sync in its own process.
 */
final readonly class SyncProcess
{
    private function __construct(
        public int $exitCode,
        public string $stdout,
        public string $stderr,
    ) {
    }

    /**
     * @param list<string> $args
     * @param array<string, string>|null $environment Null inherits the current environment
     */
    public static function run(array $args = [], ?array $environment = null): self
    {
        // Files instead of pipes, because a full pipe that nobody reads would block the process.
        $stdout = tmpfile();
        $stderr = tmpfile();
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2) . '/bin/sync', ...$args],
            [1 => $stdout, 2 => $stderr],
            $pipes,
            env_vars: $environment,
        );

        if ($process === false) {
            throw new RuntimeException('Could not start bin/sync');
        }

        $exitCode = proc_close($process);
        // The process moved the shared file positions to the end.
        rewind($stdout);
        rewind($stderr);

        return new self($exitCode, (string) stream_get_contents($stdout), (string) stream_get_contents($stderr));
    }
}
