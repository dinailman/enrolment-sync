<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

use EnrolmentSync\Database\Database;
use EnrolmentSync\Database\DatabaseConfig;
use Pdo\Pgsql;

/**
 * A throwaway PostgreSQL schema, so tests never touch the real tables.
 */
final readonly class IsolatedSchema
{
    private function __construct(public Pgsql $pdo, private string $name)
    {
    }

    public static function create(): self
    {
        $pdo = Database::connect(DatabaseConfig::fromEnvironment(getenv()));
        $name = 'test_' . bin2hex(random_bytes(8));
        $pdo->exec("CREATE SCHEMA {$name}");
        $pdo->exec("SET search_path TO {$name}");

        return new self($pdo, $name);
    }

    /**
     * @return array<string, string> Makes another process use this schema too
     */
    public function environment(): array
    {
        return ['PGOPTIONS' => "-c search_path={$this->name}"] + getenv();
    }

    public function drop(): void
    {
        $this->pdo->exec("DROP SCHEMA {$this->name} CASCADE");
    }
}
