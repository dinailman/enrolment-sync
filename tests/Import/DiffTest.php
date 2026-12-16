<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Import;

use EnrolmentSync\Csv\EnrolmentCsvReader;
use EnrolmentSync\Database\Schema;
use EnrolmentSync\Import\Diff;
use EnrolmentSync\Import\Removal;
use EnrolmentSync\Import\RowResult;
use EnrolmentSync\Tests\Support\IsolatedSchema;
use PDO;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class DiffTest extends TestCase
{
    private const string HEADER =
        'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';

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

        if ($this->schema->pdo->inTransaction()) {
            $this->schema->pdo->rollBack();
        }

        $this->schema->drop();
    }

    public function testTheSampleFileOnAnEmptyDatabase(): void
    {
        $diff = $this->diffSample();

        $expected = array_map(static fn (int $line): string => "{$line} create ok", range(1, 36));
        $expected[4] = '5 skip invalid_email';
        $expected[9] = '10 skip missing_field';
        $expected[14] = '15 conflict role_conflict_in_file';
        $expected[15] = '16 conflict role_conflict_in_file';

        self::assertSame($expected, $this->results($diff));
        self::assertSame([
            'conflict' => ['role_conflict_in_file' => 2],
            'create' => ['ok' => 32],
            'skip' => ['invalid_email' => 1, 'missing_field' => 1],
        ], $diff->counts());
        self::assertSame([], $this->removals($diff));
    }

    public function testTheSampleFileAgainChangesNothing(): void
    {
        $this->storeAccepted($this->diffSample());

        $diff = $this->diffSample();

        self::assertSame([
            'conflict' => ['role_conflict_in_file' => 2],
            'skip' => ['invalid_email' => 1, 'missing_field' => 1],
            'unchanged' => ['ok' => 32],
        ], $diff->counts());
        self::assertSame([], $this->removals($diff));
        self::assertNull($diff->olderFileWarning());
    }

    public function testTheFirstOfSeveralEqualEnrolmentsWins(): void
    {
        $this->assertResults(
            [
                '1 create ok',
                '2 skip duplicate_in_file',
                '3 skip stale_source',
                '4 skip duplicate_in_file',
                '5 create ok',
                '6 create ok',
            ],
            self::row('ann@example.com', updated: '2026-02-11'),
            self::row(' ANN@example.com ', role: 'Student', updated: '2026-02-11'),
            self::row('ann@example.com', updated: '2026-02-10'),
            self::row('ann@example.com', updated: '2026-02-12'),
            self::row('ann@example.com', 'CS101'),
            self::row('bob@example.com'),
        );
    }

    public function testEveryRowOfARoleConflictIsAConflict(): void
    {
        $this->assertResults(
            [
                '1 conflict role_conflict_in_file',
                '2 conflict role_conflict_in_file',
                '3 conflict role_conflict_in_file',
                '4 create ok',
            ],
            self::row('ann@example.com', role: 'student', updated: '2026-02-12'),
            self::row('ann@example.com', role: 'teacher', updated: '2026-02-11'),
            self::row('ann@example.com', role: 'student', updated: '2026-02-12'),
            self::row('ann@example.com', 'CS101', role: 'teacher'),
        );
    }

    public function testAnInvalidRowTakesNoPartInTheOtherChecks(): void
    {
        $this->assertResults(
            ['1 skip bad_date', '2 create ok'],
            self::row('ann@example.com', role: 'teacher', updated: 'yesterday'),
            self::row('ann@example.com', role: 'student'),
        );
    }

    /**
     * @param array<string, string> $change
     */
    #[TestWith([[], 'unchanged ok', ''])]
    #[TestWith([['name' => 'Anne,Lee'], 'update ok', 'first_name'])]
    #[TestWith([['name' => 'Ann,Leigh'], 'update ok', 'last_name'])]
    #[TestWith([['role' => 'teacher'], 'update ok', 'role'])]
    #[TestWith([['starts' => '2026-03-12'], 'update ok', 'starts_at'])]
    #[TestWith([['ends' => '2026-11-12'], 'update ok', 'ends_at'])]
    #[TestWith([['status' => 'suspended'], 'update ok', 'status'])]
    #[TestWith([['updated' => '2026-02-12'], 'update ok', 'source_updated_at'])]
    #[TestWith([
        ['updated' => '2026-02-12', 'role' => 'teacher', 'name' => 'Anne,Lee'],
        'update ok',
        'first_name role source_updated_at',
    ])]
    #[TestWith([['updated' => '2026-02-10'], 'skip stale_source', ''])]
    #[TestWith([['updated' => '2026-02-10', 'role' => 'teacher', 'name' => 'Anne,Lee'], 'skip stale_source', ''])]
    public function testComparesARowWithTheStoredEnrolment(array $change, string $expected, string $changes): void
    {
        $this->store(self::row('ann@example.com', updated: '2026-02-11'));

        $diff = $this->diff(self::row('ann@example.com', ...($change + ['updated' => '2026-02-11'])));

        self::assertSame(["1 {$expected}"], $this->results($diff));
        self::assertSame($changes, implode(' ', $diff->rows()->current()->changes));
    }

    public function testOnlyTheRowThatSuppliesTheNameReportsItAsChanged(): void
    {
        $this->store(
            self::row('ann@example.com', 'A1', updated: '2026-02-11'),
            self::row('ann@example.com', 'B1', updated: '2026-02-12'),
        );

        $this->assertResults(
            ['1 unchanged ok', '2 update ok'],
            self::row('ann@example.com', 'A1', name: 'Anne,Lee', updated: '2026-02-11'),
            self::row('ann@example.com', 'B1', name: 'Anna,Lee', updated: '2026-02-12'),
        );
    }

    public function testThePersonsNewestRowSuppliesTheName(): void
    {
        $this->store(
            self::row('ann@example.com', 'A1', name: 'Ann,Old', updated: '2026-02-11'),
            self::row('ann@example.com', 'B1', name: 'Ann,New', updated: '2026-02-12'),
            self::row('ann@example.com', 'C1', name: 'Ann,Tie', updated: '2026-02-12'),
        );

        self::assertSame(
            ['Ann New'],
            $this->schema->pdo
                ->query("SELECT first_name || ' ' || last_name FROM people")
                ->fetchAll(PDO::FETCH_COLUMN),
        );
        $this->assertResults(
            ['1 unchanged ok', '2 unchanged ok', '3 unchanged ok'],
            self::row('ann@example.com', 'A1', name: 'Ann,Old', updated: '2026-02-11'),
            self::row('ann@example.com', 'B1', name: 'Ann,New', updated: '2026-02-12'),
            self::row('ann@example.com', 'C1', name: 'Ann,Tie', updated: '2026-02-12'),
        );
    }

    public function testANameFromAnOlderRowDoesNotReplaceTheStoredOne(): void
    {
        $this->store(self::row('ann@example.com', 'A1', name: 'Ann,New', updated: '2026-02-12'));
        $older = self::row('ann@example.com', 'B1', name: 'Ann,Old', updated: '2026-02-11');
        $this->store($older);

        self::assertSame('New', $this->schema->pdo->query('SELECT last_name FROM people')->fetchColumn());
        $this->assertResults(['1 unchanged ok'], $older);
    }

    public function testEnrolmentsMissingFromTheFileAreRemoved(): void
    {
        $this->store(
            self::row('ann@example.com', 'A1'),
            self::row('ann@example.com', 'B1'),
            self::row('bob@example.com'),
        );

        $diff = $this->diff(self::row('ann@example.com', 'A1'));

        self::assertSame(['ann@example.com B1' => null, 'bob@example.com ENG120' => null], $this->removals($diff));
        self::assertNull($diff->olderFileWarning());
    }

    public function testAnEnrolmentInASkippedOrConflictingRowIsNotRemoved(): void
    {
        $this->store(self::row('ann@example.com'), self::row('bob@example.com'), self::row('cat@example.com'));

        $diff = $this->diff(
            self::row('ANN@example.com', ends: '2020-01-01'),
            self::row('bob@example.com', role: 'student'),
            self::row('bob@example.com', role: 'teacher'),
        );

        self::assertSame(['cat@example.com ENG120' => null], $this->removals($diff));
    }

    #[TestWith(['ann@example', 'invalid email "ann@example"'])]
    #[TestWith(['', 'no value for email'])]
    public function testAnUnknownEmailBlocksRemovalsForItsCourseOnly(string $email, string $problem): void
    {
        $this->store(self::row('ann@example.com', 'A1'), self::row('bob@example.com', 'B1'));

        $diff = $this->diff(self::row('cat@example.com', 'C1'), self::row($email, 'A1'));

        self::assertSame(
            ['ann@example.com A1' => "line 2: {$problem}", 'bob@example.com B1' => null],
            $this->removals($diff),
        );
        self::assertNull($diff->olderFileWarning());
    }

    #[TestWith(['ann@example.com,Ann,Lee', 'expected 9 fields, found 3'])]
    #[TestWith([',,,,,,,,', 'no value for email, first_name, last_name, course_code, role, starts_at, '
        . 'ends_at, status, source_updated_at'])]
    public function testARowWithoutAReadableCourseBlocksAllRemovals(string $record, string $problem): void
    {
        $this->store(self::row('ann@example.com', 'A1'), self::row('bob@example.com', 'B1'));

        $diff = $this->diff(self::row('cat@example.com', 'C1'), $record);

        self::assertSame(
            ['ann@example.com A1' => "line 2: {$problem}", 'bob@example.com B1' => "line 2: {$problem}"],
            $this->removals($diff),
        );
    }

    public function testImportingAnOlderFileKeepsNewerEnrolments(): void
    {
        $monday = [
            self::row('ann@example.com', updated: '2026-02-09'),
            self::row('bob@example.com', updated: '2026-02-09'),
        ];
        $this->store(...$monday);
        $this->store(
            $monday[0],
            self::row('cat@example.com', updated: '2026-02-10'),
            self::row('dan@example.com', updated: '2026-02-10'),
        );

        $diff = $this->diff(...$monday);

        self::assertSame(['1 unchanged ok', '2 create ok'], $this->results($diff));
        self::assertSame([
            'cat@example.com ENG120' => 'the stored enrolment is newer than every row in the file',
            'dan@example.com ENG120' => 'the stored enrolment is newer than every row in the file',
        ], $this->removals($diff));
        self::assertSame(
            'This file looks older than data already imported (2 removals skipped).'
                . ' Check you picked the latest export.',
            $diff->olderFileWarning(),
        );
    }

    public function testARejectedRowCanStillShowThatTheFileIsNewer(): void
    {
        $this->store(self::row('ann@example.com', updated: '2026-02-10'));

        $diff = $this->diff(
            self::row('bob@example.com', updated: '2026-02-09'),
            self::row('cat@example.com', ends: '2020-01-01', updated: '2026-02-11'),
        );

        self::assertSame(['ann@example.com ENG120' => null], $this->removals($diff));
    }

    public function testAFileOfUnknownAgeRemovesNothing(): void
    {
        $this->store(self::row('ann@example.com'));

        $diff = $this->diff(self::row('bob@example.com', updated: 'yesterday'));

        self::assertSame(
            ['ann@example.com ENG120' => 'no row in the file has a readable source_updated_at'],
            $this->removals($diff),
        );
    }

    public function testKeepsCharactersThatAreSpecialToCopy(): void
    {
        $this->store(self::row('ann@example.com', 'A\\N	\\t"1"'));

        self::assertSame(
            'A\\N	\\t"1"',
            $this->schema->pdo->query('SELECT course_code FROM enrolments')->fetchColumn(),
        );
    }

    private static function row(
        string $email,
        string $course = 'ENG120',
        string $role = 'student',
        string $status = 'active',
        string $starts = '2026-03-11',
        string $ends = '2026-11-11',
        string $updated = '2026-02-11',
        string $name = 'Ann,Lee',
    ): string {
        return "{$email},{$name},{$course},{$role},{$starts}T09:00:00,{$ends}T17:00:00,{$status},{$updated}T08:00:00";
    }

    private function diff(string ...$records): Diff
    {
        file_put_contents($this->path, self::HEADER . "\n" . implode("\n", $records) . "\n");

        return $this->diffFile($this->path);
    }

    private function diffSample(): Diff
    {
        return $this->diffFile(dirname(__DIR__, 2) . '/sample/enrolments_sample.csv');
    }

    private function diffFile(string $path): Diff
    {
        $this->schema->pdo->beginTransaction();
        $diff = new Diff($this->schema->pdo);
        $diff->load(new EnrolmentCsvReader($path)->rows());

        return $diff;
    }

    private function store(string ...$records): void
    {
        $this->storeAccepted($this->diff(...$records));
    }

    /**
     * Stands in for applying the import, which Task 8 adds.
     */
    private function storeAccepted(Diff $diff): void
    {
        $this->schema->pdo->exec(<<<'SQL'
            INSERT INTO people (email, first_name, last_name, source_updated_at)
            SELECT email, first_name, last_name, source_updated_at FROM import_rows WHERE supplies_name
            ON CONFLICT (email) DO UPDATE
            SET first_name = excluded.first_name,
                last_name = excluded.last_name,
                source_updated_at = excluded.source_updated_at;

            INSERT INTO enrolments
            SELECT people.id, course_code, role, starts_at, ends_at, status, import_rows.source_updated_at
            FROM import_rows JOIN people USING (email)
            WHERE action IN ('create', 'update')
            ON CONFLICT (person_id, course_code) DO UPDATE
            SET role = excluded.role,
                starts_at = excluded.starts_at,
                ends_at = excluded.ends_at,
                status = excluded.status,
                source_updated_at = excluded.source_updated_at;

            DELETE FROM enrolments USING import_removals removed
            WHERE removed.skipped_because IS NULL
              AND enrolments.person_id = removed.person_id
              AND enrolments.course_code = removed.course_code
            SQL);
        $this->schema->pdo->commit();
    }

    /**
     * @param list<string> $expected
     */
    private function assertResults(array $expected, string ...$records): void
    {
        self::assertSame($expected, $this->results($this->diff(...$records)));
    }

    /**
     * @return list<string>
     */
    private function results(Diff $diff): array
    {
        return array_map(
            static fn (RowResult $row): string => "{$row->line} {$row->action->value} {$row->reason->value}",
            iterator_to_array($diff->rows(), false),
        );
    }

    /**
     * @return array<string, string|null> Email and course => why it is kept, or null when it is removed
     */
    private function removals(Diff $diff): array
    {
        $removals = iterator_to_array($diff->removals(), false);

        return array_combine(
            array_map(static fn (Removal $removal): string => "{$removal->email} {$removal->courseCode}", $removals),
            array_map(static fn (Removal $removal): ?string => $removal->skippedBecause, $removals),
        );
    }
}
