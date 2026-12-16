<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use Closure;
use EnrolmentSync\Database\ConfigurationError;
use EnrolmentSync\Database\Schema;
use PDO;
use PDOException;

final class Application
{
    private const string USAGE = <<<'TEXT'
        Usage: php bin/sync <command> [options]

        Commands:
          create-schema  Create the database tables (safe to run twice)

        Options:
          -h, --help     Show this help

        TEXT;

    /**
     * @param Closure(): PDO $connect Called only by commands that need the database
     */
    public function __construct(private readonly Closure $connect)
    {
    }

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

        try {
            if ($command === 'create-schema') {
                $tables = Schema::create(($this->connect)());
                fwrite($stdout, 'Schema ready: ' . implode(', ', $tables) . "\n");

                return 0;
            }
        } catch (ConfigurationError $error) {
            fwrite($stderr, "Error: {$error->getMessage()}\n");

            return 1;
        } catch (PDOException $error) {
            // libpq messages can span several lines.
            $message = preg_replace('/\s+/', ' ', trim($error->getMessage()));
            fwrite($stderr, "Database error: {$message}\n");

            return 1;
        }

        fwrite($stderr, "Unknown command: {$command}\n\n" . self::USAGE);

        return 1;
    }
}
