<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Cli;

use EnrolmentSync\Database\Schema;
use EnrolmentSync\Import\Importer;
use EnrolmentSync\Tests\Support\EnrolmentCsv;
use EnrolmentSync\Tests\Support\IsolatedSchema;
use EnrolmentSync\Tests\Support\SyncProcess;
use EnrolmentSync\Tests\Support\SyncResult;
use PDO;
use PHPUnit\Framework\TestCase;

final class ImportApplyTest extends TestCase
{
    private const string SAMPLE = __DIR__ . '/../../sample/enrolments_sample.csv';

    private IsolatedSchema $schema;

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        $this->schema = IsolatedSchema::create();
        Schema::create($this->schema->pdo);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), $this->files);
        $this->schema->drop();
    }

    public function testImportingTheSameFileTwiceChangesNothingTheSecondTime(): void
    {
        $first = $this->import(self::SAMPLE, '--format=json');
        $stored = $this->storedRows();
        $second = $this->import(self::SAMPLE);

        self::assertSame(0, $first->exitCode);
        self::assertStringEqualsFile(dirname(__DIR__) . '/fixtures/sample-dry-run.json', $first->stdout);
        self::assertCount(32, $stored['enrolments']);
        self::assertSame(0, $second->exitCode);
        self::assertSame(<<<'TEXT'
            Imported enrolments_sample.csv.

            Rows: 36
              unchanged  ok                          32
              skip       invalid_email                1
              skip       missing_field                1
              conflict   role_conflict_in_file        2

            Updated rows: 0

            Skipped and conflict rows: 4
              line 5: skip, invalid_email: invalid email "john@example.com@example.com"
              line 10: skip, missing_field: no value for last_name
              line 15: conflict, role_conflict_in_file: the file gives this person different roles in this course
              line 16: conflict, role_conflict_in_file: the file gives this person different roles in this course

            Removed: 0

            Removals skipped: 0

            TEXT, $second->stdout);
        self::assertSame($stored, $this->storedRows());
    }

    public function testImportingMondaysFileAfterTuesdaysKeepsTuesdaysData(): void
    {
        $monday = $this->file(
            EnrolmentCsv::row('ann@example.com', role: 'student', updated: '2026-02-09'),
            EnrolmentCsv::row('bob@example.com', updated: '2026-02-09'),
        );
        $tuesday = $this->file(
            EnrolmentCsv::row('ann@example.com', role: 'teacher', updated: '2026-02-10'),
            EnrolmentCsv::row('bob@example.com', updated: '2026-02-09'),
            EnrolmentCsv::row('cat@example.com', updated: '2026-02-10'),
        );
        $this->import($tuesday);
        $stored = $this->storedRows();

        $sync = $this->import($monday);

        self::assertSame(0, $sync->exitCode);
        self::assertStringStartsWith(
            'WARNING: This file looks older than data already imported (1 removals skipped).'
                . " Check you picked the latest export.\n",
            $sync->stdout,
        );
        self::assertStringContainsString(
            "\n  line 1: skip, stale_source: older than the stored enrolment\n",
            $sync->stdout,
        );
        self::assertSame($stored, $this->storedRows());
    }

    public function testTwoImportsOfTheSameFileAtTheSameTime(): void
    {
        [$one, $other] = $this->importAtTheSameTime(self::SAMPLE, self::SAMPLE);

        self::assertSame([0, 0], [$one->exitCode, $other->exitCode], $one->stderr . $other->stderr);
        // The second one only finds these rows unchanged if it looked after the first one had finished.
        self::assertSame([[32, 0], [0, 32]], $this->schema->pdo
            ->query('SELECT created, unchanged FROM import_runs ORDER BY finished_at')
            ->fetchAll(PDO::FETCH_NUM));
        self::assertCount(32, $this->storedRows()['enrolments']);
    }

    public function testTwoDifferentImportsAtTheSameTimeEndAsIfOneCameAfterTheOther(): void
    {
        [$one, $other] = $this->importAtTheSameTime(
            $this->file(
                EnrolmentCsv::row('ann@example.com', role: 'student', updated: '2026-02-11'),
                EnrolmentCsv::row('bob@example.com', updated: '2026-02-12'),
            ),
            $this->file(
                EnrolmentCsv::row('ann@example.com', role: 'teacher', updated: '2026-02-12'),
                EnrolmentCsv::row('cat@example.com', updated: '2026-02-12'),
            ),
        );

        self::assertSame([0, 0], [$one->exitCode, $other->exitCode], $one->stderr . $other->stderr);
        self::assertContains(
            $this->schema->pdo->query(<<<'SQL'
                SELECT concat_ws(' ', email, role) FROM enrolments e JOIN people p ON p.id = e.person_id ORDER BY 1
                SQL)->fetchAll(PDO::FETCH_COLUMN),
            [
                ['ann@example.com teacher', 'cat@example.com student'],
                ['ann@example.com teacher', 'bob@example.com student'],
            ],
        );
    }

    public function testKeepsNewerDataThatAnotherProgramWritesDuringTheImport(): void
    {
        $this->import($this->file(EnrolmentCsv::row('ann@example.com', updated: '2026-02-11')));
        $otherProgram = $this->schema->connect();
        $otherProgram->beginTransaction();
        $otherProgram->exec("UPDATE people SET last_name = 'Newer', source_updated_at = '2026-02-20'");
        $otherProgram->exec("UPDATE enrolments SET role = 'assistant', source_updated_at = '2026-02-20'");

        // The import still sees the old data, so it decides to update. It then has to wait for our commit.
        $sync = SyncProcess::start(
            ['import', '--file', $this->file(
                EnrolmentCsv::row('ann@example.com', role: 'teacher', updated: '2026-02-12', name: 'Ann,Older'),
            )],
            $this->schema->environment(),
        );
        $pid = $otherProgram->query('SELECT pg_backend_pid()')->fetchColumn();
        $blocked = $this->waitFor("SELECT count(*) FROM pg_stat_activity WHERE {$pid} = ANY(pg_blocking_pids(pid))", 1);
        $otherProgram->commit();

        self::assertSame(0, $sync->wait()->exitCode);
        self::assertTrue($blocked, 'The import should have waited for the other program');
        self::assertSame(
            ['last_name' => 'Newer', 'role' => 'assistant'],
            $this->schema->pdo->query('SELECT last_name, role FROM people JOIN enrolments ON person_id = id')
                ->fetch(PDO::FETCH_ASSOC),
        );
    }

    public function testALostDatabaseConnectionStoresNothing(): void
    {
        $pdo = $this->schema->pdo;
        $pdo->query('SELECT pg_advisory_lock(' . Importer::LOCK_KEY . ')');
        $sync = SyncProcess::start(['import', '--file', self::SAMPLE], $this->schema->environment());
        $waiting = "FROM pg_locks WHERE locktype = 'advisory' AND NOT granted";
        self::assertTrue($this->waitFor("SELECT count(*) {$waiting}", 1));

        $pdo->query("SELECT pg_terminate_backend(pid) {$waiting}");
        $result = $sync->wait();
        $pdo->query('SELECT pg_advisory_unlock(' . Importer::LOCK_KEY . ')');

        self::assertSame(1, $result->exitCode);
        self::assertSame('', $result->stdout);
        self::assertMatchesRegularExpression('/\ADatabase error: .*connection.*\n\z/', $result->stderr);
        self::assertSame(['people' => [], 'enrolments' => []], $this->storedRows());
    }

    /**
     * Makes both imports wait for the lock before either can start, so that they always overlap.
     *
     * @return array{SyncResult, SyncResult}
     */
    private function importAtTheSameTime(string $file, string $otherFile): array
    {
        $pdo = $this->schema->pdo;
        $pdo->query('SELECT pg_advisory_lock(' . Importer::LOCK_KEY . ')');
        $one = SyncProcess::start(['import', '--file', $file], $this->schema->environment());
        $other = SyncProcess::start(['import', '--file', $otherFile], $this->schema->environment());
        $bothWaited = $this->waitFor(
            "SELECT count(*) FROM pg_locks WHERE locktype = 'advisory' AND NOT granted",
            2,
        );
        $pdo->query('SELECT pg_advisory_unlock(' . Importer::LOCK_KEY . ')');
        $results = [$one->wait(), $other->wait()];
        self::assertTrue($bothWaited, 'Both imports should have waited for the lock');

        return $results;
    }

    /**
     * @return bool Whether the query returned this count within ten seconds
     */
    private function waitFor(string $countQuery, int $count): bool
    {
        $deadline = microtime(true) + 10;

        do {
            usleep(20_000);

            if ($this->schema->pdo->query($countQuery)->fetchColumn() === $count) {
                return true;
            }
        } while (microtime(true) < $deadline);

        return false;
    }

    private function import(string $file, string ...$options): SyncResult
    {
        return SyncProcess::run(['import', '--file', $file, ...$options], $this->schema->environment());
    }

    private function file(string ...$records): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'csv');
        $this->files[] = $path;
        EnrolmentCsv::write($path, ...$records);

        return $path;
    }

    /**
     * Includes xmin, which changes when PostgreSQL writes a row again, even with the same values.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function storedRows(): array
    {
        $pdo = $this->schema->pdo;

        return [
            'people' => $pdo->query('SELECT xmin, * FROM people ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
            'enrolments' => $pdo->query('SELECT xmin, * FROM enrolments ORDER BY person_id, course_code')
                ->fetchAll(PDO::FETCH_ASSOC),
        ];
    }
}
