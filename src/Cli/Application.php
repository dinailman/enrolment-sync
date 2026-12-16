<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

final class Application
{
    private const string USAGE = <<<'TEXT'
        Usage: php bin/sync <command> [options]

        Options:
          -h, --help  Show this help

        TEXT;

    /**
     * @param list<string> $args Arguments after the script name
     * @param resource $stdout
     * @param resource $stderr
     * @return int Process exit code
     */
    public function run(array $args, $stdout, $stderr): int
    {
        $command = $args[0] ?? '--help';

        if ($command === '--help' || $command === '-h') {
            fwrite($stdout, self::USAGE);

            return 0;
        }

        fwrite($stderr, "Unknown command: {$command}\n\n" . self::USAGE);

        return 1;
    }
}
