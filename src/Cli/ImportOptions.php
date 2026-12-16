<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

final readonly class ImportOptions
{
    private function __construct(
        public string $file,
        public bool $dryRun,
        public Format $format,
    ) {
    }

    /**
     * @param list<string> $args Arguments after "import"
     * @throws UsageError
     */
    public static function fromArguments(array $args): self
    {
        $values = [];

        while ($args !== []) {
            $arg = array_shift($args);
            [$name, $value] = explode('=', $arg, 2) + [1 => null];

            if (!in_array($name, ['--file', '--dry-run', '--format'], true)) {
                $kind = str_starts_with($arg, '-') ? 'Unknown option' : 'Unexpected argument';

                throw new UsageError("{$kind}: {$arg}");
            }

            if (array_key_exists($name, $values)) {
                throw new UsageError("{$name} was given more than once");
            }

            if ($name === '--dry-run') {
                $values[$name] = $value === null ? true : throw new UsageError("{$name} doesn't take a value");
                continue;
            }

            if ($value === null && $args !== [] && !str_starts_with($args[0], '--')) {
                $value = array_shift($args);
            }

            $values[$name] = ($value ?? '') !== '' ? $value : throw new UsageError("{$name} needs a value");
        }

        $format = $values['--format'] ?? Format::Text->value;

        return new self(
            $values['--file'] ?? throw new UsageError('--file is required'),
            $values['--dry-run'] ?? false,
            Format::tryFrom($format) ?? throw new UsageError("Unknown format: {$format}"),
        );
    }
}
