<?php

declare(strict_types=1);

namespace EnrolmentSync\Database;

use SensitiveParameter;

final readonly class DatabaseConfig
{
    private const array VARIABLES = ['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASSWORD'];

    private function __construct(
        public string $host,
        public int $port,
        public string $name,
        public string $user,
        #[SensitiveParameter]
        public string $password,
    ) {
    }

    /**
     * @param array<string, string> $environment
     * @throws ConfigurationError
     */
    public static function fromEnvironment(#[SensitiveParameter] array $environment): self
    {
        $missing = array_filter(
            self::VARIABLES,
            static fn (string $name): bool => ($environment[$name] ?? '') === '',
        );

        if ($missing !== []) {
            throw new ConfigurationError('Missing database settings: ' . implode(', ', $missing));
        }

        $port = filter_var(
            $environment['DB_PORT'],
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 65535]],
        );

        if ($port === false) {
            throw new ConfigurationError("DB_PORT must be a port number, got \"{$environment['DB_PORT']}\"");
        }

        return new self(
            $environment['DB_HOST'],
            $port,
            $environment['DB_NAME'],
            $environment['DB_USER'],
            $environment['DB_PASSWORD'],
        );
    }
}
