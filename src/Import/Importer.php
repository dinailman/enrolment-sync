<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Csv\EnrolmentCsvReader;
use EnrolmentSync\Database\ConfigurationError;
use EnrolmentSync\Database\Schema;
use Pdo\Pgsql;

final readonly class Importer
{
    public function __construct(private Pgsql $pdo)
    {
    }

    /**
     * Works out what importing the file would change, and changes nothing.
     *
     * @param callable(Diff): void $report Called once; the diff can't be used after it returns
     */
    public function preview(string $path, callable $report): void
    {
        if (!Schema::exists($this->pdo)) {
            throw new ConfigurationError("The tables don't exist yet. Run: php bin/sync create-schema");
        }

        $this->pdo->beginTransaction();

        try {
            // Every query sees the same data, even when another import finishes in between.
            $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $diff = new Diff($this->pdo);
            // From here on PostgreSQL refuses any write, except to the temporary tables.
            $this->pdo->exec('SET TRANSACTION READ ONLY');
            $diff->load(new EnrolmentCsvReader($path)->rows());
            $report($diff);
        } finally {
            $this->pdo->rollBack();
        }
    }
}
