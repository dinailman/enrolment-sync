<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Import;

use EnrolmentSync\Database\Schema;
use EnrolmentSync\Import\ImportBusy;
use EnrolmentSync\Import\Importer;
use EnrolmentSync\Tests\Support\EnrolmentCsv;
use EnrolmentSync\Tests\Support\IsolatedSchema;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

final class ImporterTest extends TestCase
{
    private IsolatedSchema $schema;
    private string $path;

    protected function setUp(): void
    {
        $this->schema = IsolatedSchema::create();
        $this->path = (string) tempnam(sys_get_temp_dir(), 'csv');
        Schema::create($this->schema->pdo);
    }

    protected function tearDown(): void
    {
        unlink($this->path);
        $this->schema->drop();
    }

    public function testAPreviewWritesNothing(): void
    {
        EnrolmentCsv::write($this->path, EnrolmentCsv::row('ann@example.com'));

        new Importer($this->schema->pdo)->preview($this->path, self::ignore(...));

        $this->assertNothingIsStored();
        self::assertFalse($this->schema->pdo->inTransaction());
    }

    public function testPostgresRefusesAWriteDuringAPreview(): void
    {
        EnrolmentCsv::write($this->path, EnrolmentCsv::row('ann@example.com'));
        $this->expectException(PDOException::class);
        $this->expectExceptionMessage('cannot execute DELETE in a read-only transaction');

        new Importer($this->schema->pdo)->preview($this->path, function (): void {
            $this->schema->pdo->exec('DELETE FROM enrolments');
        });
    }

    public function testStoresNormalisedValues(): void
    {
        $this->import(EnrolmentCsv::row(' ANN@Example.com', ' ENG120 ', 'Student', name: "ann,O'BRIEN"));

        self::assertSame([[
            'email' => 'ann@example.com',
            'first_name' => 'Ann',
            'last_name' => "O'Brien",
            'course_code' => 'ENG120',
            'role' => 'student',
            'starts_at' => '2026-03-10 20:00:00',
            'ends_at' => '2026-11-11 04:00:00',
            'status' => 'active',
            'source_updated_at' => '2026-02-10 19:00:00',
        ]], $this->schema->pdo->query(<<<'SQL'
            SELECT email, first_name, last_name, course_code, role,
                   starts_at AT TIME ZONE 'UTC' AS starts_at,
                   ends_at AT TIME ZONE 'UTC' AS ends_at,
                   status,
                   e.source_updated_at AT TIME ZONE 'UTC' AS source_updated_at
            FROM enrolments e JOIN people p ON p.id = e.person_id
            SQL)->fetchAll(PDO::FETCH_ASSOC));
    }

    public function testUpdatesAndRemovesSoThatTheDatabaseMatchesTheFile(): void
    {
        $this->import(
            EnrolmentCsv::row('ann@example.com', 'A1'),
            EnrolmentCsv::row('bob@example.com', 'B1'),
            EnrolmentCsv::row('cat@example.com', 'C1'),
        );

        $this->import(
            EnrolmentCsv::row('ann@example.com', 'A1', 'teacher'),
            EnrolmentCsv::row('not-an-email', 'C1'),
            EnrolmentCsv::row('dan@example.com', 'D1'),
        );

        // Row 2 could be about cat, so cat stays. Nothing in the file could be about bob.
        self::assertSame(
            ['ann@example.com A1 teacher', 'cat@example.com C1 student', 'dan@example.com D1 student'],
            $this->enrolments(),
        );
    }

    public function testRecordsEachImport(): void
    {
        $this->import(EnrolmentCsv::row('ann@example.com', 'A1'), EnrolmentCsv::row('bob@example.com', 'B1'));
        $this->import(
            EnrolmentCsv::row('ann@example.com', 'A1'),
            EnrolmentCsv::row('ann@example.com', 'A1'),
            EnrolmentCsv::row('cat@example.com', 'C1', 'student'),
            EnrolmentCsv::row('cat@example.com', 'C1', 'teacher'),
            EnrolmentCsv::row('dan@example.com', 'D1'),
        );

        self::assertSame([
            'file_name' => basename($this->path),
            'file_sha256' => hash_file('sha256', $this->path),
            'in_order' => true,
            'created' => 1,
            'updated' => 0,
            'unchanged' => 1,
            'skipped' => 1,
            'conflicts' => 2,
            'removed' => 1,
        ], $this->schema->pdo->query(<<<'SQL'
            SELECT file_name, file_sha256, started_at < finished_at AS in_order,
                   created, updated, unchanged, skipped, conflicts, removed
            FROM import_runs ORDER BY id DESC LIMIT 1
            SQL)->fetch(PDO::FETCH_ASSOC));
    }

    public function testOneEndlessCourseCodeDoesNotStopTheImport(): void
    {
        // Longer than PostgreSQL can index. Random, because repeated text would be compressed.
        $endless = bin2hex(random_bytes(3_000));

        $this->import(EnrolmentCsv::row('ann@example.com', $endless), EnrolmentCsv::row('bob@example.com', 'B1'));

        self::assertSame(['bob@example.com B1 student'], $this->enrolments());
    }

    public function testStoresNothingWhenTheLastStepFails(): void
    {
        $this->schema->pdo->exec('ALTER TABLE import_runs ADD CONSTRAINT always_fails CHECK (created < 0)');

        try {
            $this->import(EnrolmentCsv::row('ann@example.com'));
            self::fail('The import should have failed');
        } catch (PDOException $error) {
            self::assertStringContainsString('always_fails', $error->getMessage());
        }

        $this->assertNothingIsStored();
    }

    public function testStopsWhenAnotherImportKeepsRunning(): void
    {
        $other = $this->schema->connect();
        $other->query('SELECT pg_advisory_lock(' . Importer::LOCK_KEY . ')');
        EnrolmentCsv::write($this->path, EnrolmentCsv::row('ann@example.com'));
        $start = microtime(true);

        try {
            new Importer($this->schema->pdo, maxWaitInSeconds: 1)->apply($this->path, self::ignore(...));
            self::fail('The import should have stopped');
        } catch (ImportBusy $error) {
            self::assertSame('another import is running, try again', $error->getMessage());
            self::assertEqualsWithDelta(1, microtime(true) - $start, 0.9);
        }

        $this->assertNothingIsStored();
        $other->query('SELECT pg_advisory_unlock(' . Importer::LOCK_KEY . ')');
        $this->import(EnrolmentCsv::row('ann@example.com'));
        self::assertSame(['ann@example.com ENG120 student'], $this->enrolments());
    }

    private static function ignore(): void
    {
    }

    private function import(string ...$records): void
    {
        EnrolmentCsv::write($this->path, ...$records);
        new Importer($this->schema->pdo)->apply($this->path, self::ignore(...));
    }

    /**
     * @return list<string>
     */
    private function enrolments(): array
    {
        return $this->schema->pdo->query(<<<'SQL'
            SELECT concat_ws(' ', email, course_code, role)
            FROM enrolments e JOIN people p ON p.id = e.person_id
            ORDER BY 1
            SQL)->fetchAll(PDO::FETCH_COLUMN);
    }

    private function assertNothingIsStored(): void
    {
        self::assertSame(0, $this->schema->pdo->query(
            'SELECT (SELECT count(*) FROM people) + (SELECT count(*) FROM enrolments)
                  + (SELECT count(*) FROM import_runs)',
        )->fetchColumn());
    }
}
