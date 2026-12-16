<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use Closure;
use EnrolmentSync\Csv\CsvFileError;
use EnrolmentSync\Database\ConfigurationError;
use EnrolmentSync\Database\Schema;
use EnrolmentSync\Import\Diff;
use EnrolmentSync\Import\Importer;
use PDOException;
use Pdo\Pgsql;

final class Application
{
    private const string USAGE = <<<'TEXT'
        Usage: php bin/sync <command> [options]

        Commands:
          create-schema    Create the database tables (safe to run twice)
          import           Import a CSV file

        Options for import:
          --file <csv>     The file to import (required)
          --dry-run        Show what would change, without changing anything
          --format <name>  text (default) or json

        Options:
          -h, --help       Show this help

        TEXT;

    /**
     * @param Closure(): Pgsql $connect Called only by commands that need the database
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
        $output = new Output($stdout);
        $errors = new Output($stderr);

        try {
            if ($args === [] || array_intersect(['-h', '--help'], $args) !== []) {
                $output->write(self::USAGE);

                return 0;
            }

            $command = array_shift($args);

            match ($command) {
                'create-schema' => $this->createSchema($args, $output),
                'import' => $this->import(ImportOptions::fromArguments($args), $output, $errors),
                default => throw new UsageError("Unknown command: {$command}"),
            };

            return 0;
        } catch (UsageError $error) {
            fwrite($stderr, "{$error->getMessage()}\n\n" . self::USAGE);
        } catch (ConfigurationError | CsvFileError | OutputError $error) {
            fwrite($stderr, "Error: {$error->getMessage()}\n");
        } catch (PDOException $error) {
            // libpq messages can span several lines.
            $message = preg_replace('/\s+/', ' ', trim($error->getMessage()));
            fwrite($stderr, "Database error: {$message}\n");
        }

        return 1;
    }

    /**
     * @param list<string> $args
     */
    private function createSchema(array $args, Output $output): void
    {
        if ($args !== []) {
            throw new UsageError("Unexpected argument: {$args[0]}");
        }

        $tables = Schema::create(($this->connect)());
        $output->write('Schema ready: ' . implode(', ', $tables) . "\n");
    }

    private function import(ImportOptions $options, Output $output, Output $errors): void
    {
        if (!$options->dryRun) {
            throw new UsageError("Applying an import isn't built yet. Use --dry-run.");
        }

        new Importer(($this->connect)())->preview(
            $options->file,
            static function (Diff $diff) use ($options, $output, $errors): void {
                if ($options->format === Format::Text) {
                    new TextReport($output)->writePreview($diff, $options->file);

                    return;
                }

                $notes = new TextReport($errors);
                $notes->writeWarning($diff);

                if ($diff->removalCounts() !== ['removed' => 0, 'skipped' => 0]) {
                    $notes->writeRemovals($diff);
                }

                new JsonReport($output)->write($diff);
            },
        );
    }
}
