<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Csv\EnrolmentCsvReader;
use EnrolmentSync\Database\ConfigurationError;
use EnrolmentSync\Database\Schema;
use Pdo\Pgsql;
use PDOException;
use Throwable;

final readonly class Importer
{
    /** Any number works, as long as every import uses the same one. */
    public const int LOCK_KEY = 1_162_760_780;

    private const string LOCK_TIMEOUT = '55P03';

    public function __construct(private Pgsql $pdo, private int $maxWaitInSeconds = 30)
    {
    }

    /**
     * Works out what importing the file would change, and changes nothing.
     *
     * @param callable(Diff): void $report Called once; the diff can't be used after it returns
     */
    public function preview(string $path, callable $report): void
    {
        $this->requireTables();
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

    /**
     * Imports the file: either completely, or not at all.
     *
     * @param callable(Diff): void $report Called once, after the changes are saved; the diff can't be used
     *                                     after it returns
     * @param string|null $fileName The name to record, when the path isn't the name the user knows
     * @param string|null $expectedFingerprint Only import if the diff still has this fingerprint
     * @throws ImportBusy
     * @throws DiffChanged
     */
    public function apply(
        string $path,
        callable $report,
        ?string $fileName = null,
        ?string $expectedFingerprint = null,
    ): void {
        $this->requireTables();
        $this->pdo->beginTransaction();

        try {
            // With REPEATABLE READ, we would still see the data from before we waited for the lock.
            $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $this->waitForOtherImports();
            $diff = new Diff($this->pdo);
            $diff->load(new EnrolmentCsvReader($path)->rows());

            if ($expectedFingerprint !== null && $diff->fingerprint() !== $expectedFingerprint) {
                throw new DiffChanged('data changed since your preview, preview again');
            }

            $this->storePeople();
            $this->storeEnrolments();
            $this->removeEnrolments();
            $this->recordRun($diff, $path, $fileName ?? basename($path));
            $this->pdo->commit();
        } catch (Throwable $error) {
            $this->rollBackAfter($error);
        }

        // The lock is free again by now, so a slow reader of the report doesn't hold up other imports.
        try {
            $report($diff);
        } finally {
            $diff->drop();
        }
    }

    private function requireTables(): void
    {
        if (!Schema::exists($this->pdo)) {
            throw new ConfigurationError("The tables don't exist yet. Run: php bin/sync create-schema");
        }
    }

    /**
     * Takes a lock that PostgreSQL releases when the transaction ends, whatever the reason.
     */
    private function waitForOtherImports(): void
    {
        $this->pdo->exec("SET LOCAL lock_timeout = '{$this->maxWaitInSeconds}s'");

        try {
            $this->pdo->query('SELECT pg_advisory_xact_lock(' . self::LOCK_KEY . ')');
        } catch (PDOException $error) {
            throw $error->getCode() === self::LOCK_TIMEOUT
                ? new ImportBusy('another import is running, try again', previous: $error)
                : $error;
        }

        $this->pdo->exec('SET LOCAL lock_timeout TO DEFAULT');
    }

    private function rollBackAfter(Throwable $error): never
    {
        try {
            $this->pdo->rollBack();
        } catch (PDOException) {
            // The connection is gone, so PostgreSQL rolls back by itself. The first error says why.
        }

        throw $error;
    }

    private function storePeople(): void
    {
        $this->pdo->exec(<<<'SQL'
            INSERT INTO people (email, first_name, last_name, source_updated_at)
            SELECT email, first_name, last_name, source_updated_at
            FROM import_rows
            WHERE supplies_name
            ON CONFLICT (email) DO UPDATE
            SET first_name        = excluded.first_name,
                last_name         = excluded.last_name,
                source_updated_at = excluded.source_updated_at
            WHERE people.source_updated_at <= excluded.source_updated_at
              AND (people.first_name, people.last_name, people.source_updated_at)
                  IS DISTINCT FROM (excluded.first_name, excluded.last_name, excluded.source_updated_at)
            SQL);
    }

    private function storeEnrolments(): void
    {
        $this->pdo->exec(<<<'SQL'
            INSERT INTO enrolments AS stored
                (person_id, course_code, role, starts_at, ends_at, status, source_updated_at)
            SELECT people.id, r.course_code, r.role, r.starts_at, r.ends_at, r.status, r.source_updated_at
            FROM import_rows r
            JOIN people ON people.email = r.email
            WHERE r.action IN ('create', 'update')
            ON CONFLICT (person_id, course_code) DO UPDATE
            SET role              = excluded.role,
                starts_at         = excluded.starts_at,
                ends_at           = excluded.ends_at,
                status            = excluded.status,
                source_updated_at = excluded.source_updated_at
            WHERE stored.source_updated_at <= excluded.source_updated_at
              AND (stored.role, stored.starts_at, stored.ends_at, stored.status, stored.source_updated_at)
                  IS DISTINCT FROM
                  (excluded.role, excluded.starts_at, excluded.ends_at, excluded.status, excluded.source_updated_at)
            SQL);
    }

    private function removeEnrolments(): void
    {
        $this->pdo->exec(<<<'SQL'
            DELETE FROM enrolments
            USING import_removals removal
            WHERE removal.skipped_because IS NULL
              AND enrolments.person_id = removal.person_id
              AND enrolments.course_code = removal.course_code
            SQL);
    }

    private function recordRun(Diff $diff, string $path, string $fileName): void
    {
        $counts = array_map(array_sum(...), $diff->counts());

        // now() is when the transaction started, so before any waiting.
        $this->pdo->prepare(<<<'SQL'
            INSERT INTO import_runs (
                file_name, file_sha256, started_at, finished_at,
                created, updated, unchanged, skipped, conflicts, removed
            ) VALUES (?, ?, now(), clock_timestamp(), ?, ?, ?, ?, ?, ?)
            SQL)->execute([
                mb_scrub($fileName, 'UTF-8'),
                hash_file('sha256', $path),
                $counts[Action::Create->value] ?? 0,
                $counts[Action::Update->value] ?? 0,
                $counts[Action::Unchanged->value] ?? 0,
                $counts[Action::Skip->value] ?? 0,
                $counts[Action::Conflict->value] ?? 0,
                $diff->removalCounts()['removed'],
            ]);
    }
}
