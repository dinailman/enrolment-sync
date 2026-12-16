<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Cli;

use EnrolmentSync\Database\Schema;
use EnrolmentSync\Tests\Support\IsolatedSchema;
use EnrolmentSync\Tests\Support\SyncProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ImportPreviewTest extends TestCase
{
    private const string HEADER =
        "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n";

    private const string OLDER_FILE_WARNING = 'WARNING: This file looks older than data already imported '
        . '(1 removals skipped). Check you picked the latest export.';

    private IsolatedSchema $schema;
    private string $path;

    protected function setUp(): void
    {
        $this->schema = IsolatedSchema::create();
        $this->path = (string) tempnam(sys_get_temp_dir(), 'csv');
    }

    protected function tearDown(): void
    {
        unlink($this->path);
        $this->schema->drop();
    }

    public function testTheSampleFileAsJsonByteForByte(): void
    {
        Schema::create($this->schema->pdo);

        $sync = $this->dryRun(dirname(__DIR__, 2) . '/sample/enrolments_sample.csv', '--format=json');

        self::assertSame('', $sync->stderr);
        self::assertStringEqualsFile(dirname(__DIR__) . '/fixtures/sample-dry-run.json', $sync->stdout);
        self::assertSame(0, $sync->exitCode);
    }

    public function testJsonStdoutHoldsNothingButTheRows(): void
    {
        $this->storeThreeEnrolments();

        $sync = $this->dryRun($this->olderFile(), '--format', 'json');

        self::assertSame(['rows' => [
            ['line' => 1, 'action' => 'update', 'reason' => 'ok'],
            ['line' => 2, 'action' => 'skip', 'reason' => 'invalid_email'],
            ['line' => 3, 'action' => 'create', 'reason' => 'ok'],
        ]], json_decode($sync->stdout, true, flags: JSON_THROW_ON_ERROR));
        self::assertStringEndsWith("]}\n", $sync->stdout);
        self::assertSame(1, substr_count($sync->stdout, "\n"));
        $warning = self::OLDER_FILE_WARNING;
        self::assertSame(<<<TEXT
            {$warning}


            Will be removed: 1
              bob@example.com, B1, student

            Removals skipped: 1
              cat@example.com, C1, teacher: the stored enrolment is newer than every row in the file

            TEXT, $sync->stderr);
        self::assertSame(0, $sync->exitCode);
    }

    public function testTextShowsEverythingAPersonNeedsToDecide(): void
    {
        $this->storeThreeEnrolments();

        $sync = $this->dryRun($this->olderFile());

        $warning = self::OLDER_FILE_WARNING;
        $name = basename($this->path);
        self::assertSame(<<<TEXT
            {$warning}

            Dry run of {$name}. Nothing was written.

            Rows: 3
              create     ok                           1
              update     ok                           1
              skip       invalid_email                1

            Updated rows: 1
              line 1: role, status

            Skipped and conflict rows: 1
              line 2: skip, invalid_email: invalid email "dan@example"

            Will be removed: 1
              bob@example.com, B1, student

            Removals skipped: 1
              cat@example.com, C1, teacher: the stored enrolment is newer than every row in the file

            TEXT, $sync->stdout);
        self::assertSame('', $sync->stderr);
        self::assertSame(0, $sync->exitCode);
    }

    public function testTextPointsOutThatOnlyTheTimestampChanged(): void
    {
        $this->storeThreeEnrolments();

        $sync = $this->dryRun($this->file('ann@example.com,Ann,Lee,A1,student,2026-03-11T09:00,2026-11-11T17:00,'
            . 'active,2026-02-13T08:00'));

        self::assertStringContainsString("\n  line 1: only source_updated_at\n", $sync->stdout);
    }

    public function testInvalidUtf8AndControlCharactersNeverReachTheOutput(): void
    {
        Schema::create($this->schema->pdo);
        $file = $this->file(
            "ann@example.com,Ren\xE9,Lee,A1,student,2026-03-11T09:00,2026-11-11T17:00,active,2026-02-11T08:00",
            "bob@example.com,Bob,Lee,A1,\"\e[31m\nadmin\",2026-03-11T09:00,2026-11-11T17:00,active,2026-02-11T08:00",
        );

        $json = $this->dryRun($file, '--format=json');
        $text = $this->dryRun($file);

        self::assertSame(['rows' => [
            ['line' => 1, 'action' => 'skip', 'reason' => 'missing_field'],
            ['line' => 2, 'action' => 'skip', 'reason' => 'missing_field'],
        ]], json_decode($json->stdout, true, flags: JSON_THROW_ON_ERROR));
        self::assertStringContainsString("\n  line 1: skip, missing_field: not valid UTF-8\n", $text->stdout);
        self::assertStringContainsString(
            "\n  line 2: skip, missing_field: unknown role \"�[31m�admin\"\n",
            $text->stdout,
        );
        self::assertTrue(mb_check_encoding($text->stdout, 'UTF-8'));
    }

    #[TestWith(['json'])]
    #[TestWith(['text'])]
    public function testARejectedFilePrintsNothingOnStdout(string $format): void
    {
        Schema::create($this->schema->pdo);

        $sync = $this->dryRun($this->file(), "--format={$format}");

        self::assertSame('', $sync->stdout);
        self::assertSame("Error: The file has a header but no data rows\n", $sync->stderr);
        self::assertSame(1, $sync->exitCode);
    }

    public function testSaysHowToCreateMissingTables(): void
    {
        $sync = $this->dryRun($this->olderFile(), '--format=json');

        self::assertSame('', $sync->stdout);
        self::assertSame(
            "Error: The tables don't exist yet. Run: php bin/sync create-schema\n",
            $sync->stderr,
        );
        self::assertSame(1, $sync->exitCode);
    }

    private function dryRun(string $file, string ...$options): SyncProcess
    {
        return SyncProcess::run(['import', '--file', $file, '--dry-run', ...$options], $this->schema->environment());
    }

    private function file(string ...$records): string
    {
        file_put_contents($this->path, self::HEADER . implode('', array_map(
            static fn (string $record): string => "{$record}\n",
            $records,
        )));

        return $this->path;
    }

    /**
     * Changes A1, has no B1, and is older than C1.
     */
    private function olderFile(): string
    {
        return $this->file(
            'ann@example.com,Ann,Lee,A1,teacher,2026-03-11T09:00,2026-11-11T17:00,suspended,2026-02-11T08:00',
            'dan@example,Dan,Lee,D1,student,2026-03-11T09:00,2026-11-11T17:00,active,2026-02-11T08:00',
            'eve@example.com,Eve,Lee,E1,student,2026-03-11T09:00,2026-11-11T17:00,active,2026-02-12T08:00',
        );
    }

    private function storeThreeEnrolments(): void
    {
        Schema::create($this->schema->pdo);
        $this->schema->pdo->exec(<<<'SQL'
            INSERT INTO people (email, first_name, last_name, source_updated_at) VALUES
                ('ann@example.com', 'Ann', 'Lee', '2026-02-11 08:00+13'),
                ('bob@example.com', 'Bob', 'Lee', '2026-02-11 08:00+13'),
                ('cat@example.com', 'Cat', 'Lee', '2026-02-20 08:00+13');

            INSERT INTO enrolments
            SELECT people.id, course_code, role,
                   '2026-03-11 09:00+13', '2026-11-11 17:00+13', 'active', source_updated_at
            FROM people JOIN (VALUES
                ('ann@example.com', 'A1', 'student'),
                ('bob@example.com', 'B1', 'student'),
                ('cat@example.com', 'C1', 'teacher')
            ) AS stored (email, course_code, role) USING (email)
            SQL);
    }
}
