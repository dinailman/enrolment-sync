<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

use RuntimeException;

/**
 * The real bin/sync, running in its own process.
 */
final readonly class SyncProcess
{
    /**
     * @param resource $process
     * @param resource $stdout
     * @param resource $stderr
     */
    private function __construct(private mixed $process, private mixed $stdout, private mixed $stderr)
    {
    }

    /**
     * @param list<string> $args
     * @param array<string, string>|null $environment Null inherits the current environment
     */
    public static function run(array $args = [], ?array $environment = null): SyncResult
    {
        return self::start($args, $environment)->wait();
    }

    /**
     * @param list<string> $args
     * @param array<string, string>|null $environment Null inherits the current environment
     */
    public static function start(array $args, ?array $environment = null): self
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

        return new self($process, $stdout, $stderr);
    }

    public function wait(): SyncResult
    {
        $exitCode = proc_close($this->process);
        // The process moved the shared file positions to the end.
        rewind($this->stdout);
        rewind($this->stderr);

        return new SyncResult(
            $exitCode,
            (string) stream_get_contents($this->stdout),
            (string) stream_get_contents($this->stderr),
        );
    }
}
