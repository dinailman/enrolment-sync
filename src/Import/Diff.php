<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use DateTimeImmutable;
use EnrolmentSync\Csv\CsvRow;
use Generator;
use PDO;
use Pdo\Pgsql;

/**
 * Works out what an import would change. It only writes to its own temporary tables.
 *
 * Load it in a transaction, so that every comparison sees the same data. The result can still be read
 * after a commit, until drop() is called.
 */
final readonly class Diff
{
    private const int BATCH_SIZE = 1_000;

    private const array COLUMNS = [
        'line',
        'action',
        'reason',
        'problem',
        'email',
        'first_name',
        'last_name',
        'course_code',
        'role',
        'starts_at',
        'ends_at',
        'status',
        'source_updated_at',
    ];

    public function __construct(private Pgsql $pdo)
    {
        // Every row of the file is here. Rows without an action are still undecided.
        $this->pdo->exec(<<<'SQL'
            CREATE TEMPORARY TABLE import_rows (
                line              integer PRIMARY KEY,
                action            text,
                reason            text,
                problem           text,
                email             text,
                first_name        text,
                last_name         text,
                course_code       text,
                role              text,
                starts_at         timestamptz,
                ends_at           timestamptz,
                status            text,
                source_updated_at timestamptz,
                supplies_name     boolean NOT NULL DEFAULT false,
                changes           text[]  NOT NULL DEFAULT '{}'
            )
            SQL);
        $this->pdo->exec(<<<'SQL'
            CREATE TEMPORARY TABLE import_removals (
                person_id       bigint  NOT NULL,
                email           text    NOT NULL,
                course_code     text    NOT NULL,
                role            text    NOT NULL,
                newer_than_file boolean NOT NULL,
                skipped_because text
            )
            SQL);
    }

    /**
     * @param iterable<CsvRow> $rows
     */
    public function load(iterable $rows): void
    {
        $this->stage($rows);
        $this->compareRowsWithEachOther();
        $this->compareRowsWithStoredData();
        $this->findRemovals();
    }

    public function drop(): void
    {
        $this->pdo->exec('DROP TABLE pg_temp.import_rows, pg_temp.import_removals');
    }

    /**
     * @param Action ...$actions Only rows with one of these actions, or every row when left out
     * @return Generator<int, RowResult> In line order
     */
    public function rows(Action ...$actions): Generator
    {
        $values = array_map(static fn (Action $action): string => "'{$action->value}'", $actions);
        $filter = $values === [] ? '' : 'WHERE action IN (' . implode(', ', $values) . ')';
        $rows = $this->pdo->query(<<<SQL
            SELECT line, action, reason, problem, array_to_string(changes, ',') AS changes,
                   first_name || ' ' || last_name AS name, email, course_code, role
            FROM import_rows
            {$filter}
            ORDER BY line
            SQL);

        while (($row = $rows->fetch(PDO::FETCH_ASSOC)) !== false) {
            yield new RowResult(
                $row['line'],
                Action::from($row['action']),
                Reason::from($row['reason']),
                $row['problem'],
                $row['changes'] === '' ? [] : explode(',', $row['changes']),
                $row['name'],
                $row['email'],
                $row['course_code'],
                $row['role'] === null ? null : Role::from($row['role']),
            );
        }
    }

    /**
     * @return array<string, array<string, int>> Number of rows per action and reason
     */
    public function counts(): array
    {
        $counts = [];
        $rows = $this->pdo->query(
            'SELECT action, reason, count(*) AS rows FROM import_rows GROUP BY action, reason ORDER BY action, reason',
        );

        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $counts[$row['action']][$row['reason']] = $row['rows'];
        }

        return $counts;
    }

    /**
     * @return Generator<int, Removal> Stored enrolments that are not in the file, including those that are kept
     */
    public function removals(): Generator
    {
        $rows = $this->pdo->query(
            'SELECT email, course_code, role, skipped_because FROM import_removals ORDER BY email, course_code',
        );

        while (($row = $rows->fetch(PDO::FETCH_ASSOC)) !== false) {
            yield new Removal($row['email'], $row['course_code'], Role::from($row['role']), $row['skipped_because']);
        }
    }

    /**
     * @return array{removed: int, skipped: int}
     */
    public function removalCounts(): array
    {
        return $this->pdo->query(<<<'SQL'
            SELECT count(*) FILTER (WHERE skipped_because IS NULL) AS removed,
                   count(*) FILTER (WHERE skipped_because IS NOT NULL) AS skipped
            FROM import_removals
            SQL)->fetch(PDO::FETCH_ASSOC);
    }

    /**
     * The same for two diffs that do the same to every row and remove the same enrolments.
     */
    public function fingerprint(): string
    {
        return $this->pdo->query(<<<'SQL'
            SELECT encode(sha256(convert_to(concat(
                (SELECT string_agg(row(line, action, reason, changes)::text, E'\n' ORDER BY line) FROM import_rows),
                E'\n\n',
                (SELECT string_agg(row(email, course_code, role, skipped_because)::text, E'\n'
                                   ORDER BY person_id, course_code) FROM import_removals)
            ), 'UTF8')), 'hex')
            SQL)->fetchColumn();
    }

    public function olderFileWarning(): ?string
    {
        $skipped = $this->pdo->query('SELECT count(*) FROM import_removals WHERE newer_than_file')->fetchColumn();

        return $skipped === 0 ? null : "This file looks older than data already imported ({$skipped} removals skipped)."
            . ' Check you picked the latest export.';
    }

    /**
     * @param iterable<CsvRow> $rows
     */
    private function stage(iterable $rows): void
    {
        $batch = [];

        foreach ($rows as $row) {
            $batch[] = self::encode([$row->line, ...self::values(RowValidator::validate($row))]);

            if (count($batch) === self::BATCH_SIZE) {
                $this->copy($batch);
                $batch = [];
            }
        }

        $this->copy($batch);
        // Without statistics, PostgreSQL would plan the joins below for a nearly empty table.
        $this->pdo->exec('ANALYZE import_rows');
    }

    /**
     * @param list<string> $batch
     */
    private function copy(array $batch): void
    {
        if ($batch !== []) {
            $this->pdo->copyFromArray('import_rows', $batch, "\t", '\\\\N', implode(', ', self::COLUMNS));
        }
    }

    /**
     * @return list<string|null> Every column after the line number
     */
    private static function values(Enrolment|RejectedRow $row): array
    {
        $time = static fn (?DateTimeImmutable $time): ?string => $time?->format('Y-m-d H:i:s.uP');

        if ($row instanceof RejectedRow) {
            return [
                Action::Skip->value,
                $row->reason->value,
                $row->problem,
                $row->email,
                null,
                null,
                $row->courseCode,
                null,
                null,
                null,
                null,
                $time($row->sourceUpdatedAt),
            ];
        }

        return [
            null,
            null,
            null,
            $row->email,
            $row->firstName,
            $row->lastName,
            $row->courseCode,
            $row->role->value,
            $time($row->startsAt),
            $time($row->endsAt),
            $row->status->value,
            $time($row->sourceUpdatedAt),
        ];
    }

    /**
     * One line in the text format of COPY.
     *
     * @param list<int|string|null> $values
     */
    private static function encode(array $values): string
    {
        return implode("\t", array_map(
            static fn (int|string|null $value): string => $value === null
                ? '\\N'
                : strtr((string) $value, ['\\' => '\\\\', "\t" => '\\t', "\n" => '\\n', "\r" => '\\r']),
            $values,
        ));
    }

    /**
     * D3 and D4: role conflicts first, then repeats of an earlier row.
     */
    private function compareRowsWithEachOther(): void
    {
        $this->pdo->exec(<<<'SQL'
            WITH compared AS (
                SELECT line,
                       source_updated_at,
                       min(role) OVER same_enrolment <> max(role) OVER same_enrolment AS roles_differ,
                       first_value(line) OVER in_order AS first_line,
                       first_value(source_updated_at) OVER in_order AS first_updated_at
                FROM import_rows
                WHERE action IS NULL
                WINDOW same_enrolment AS (PARTITION BY email, course_code),
                       in_order AS (PARTITION BY email, course_code ORDER BY line)
            )
            UPDATE import_rows
            SET action  = CASE WHEN roles_differ THEN 'conflict' ELSE 'skip' END,
                reason  = CASE WHEN roles_differ THEN 'role_conflict_in_file'
                               WHEN compared.source_updated_at < first_updated_at THEN 'stale_source'
                               ELSE 'duplicate_in_file' END,
                problem = CASE WHEN roles_differ THEN 'the file gives this person different roles in this course'
                               WHEN compared.source_updated_at < first_updated_at
                                   THEN format('repeats line %s with older data', first_line)
                               ELSE format('repeats line %s', first_line) END
            FROM compared
            WHERE compared.line = import_rows.line
              AND (roles_differ OR compared.line <> first_line)
            SQL);
    }

    /**
     * D2, D5, D10 and D25: what the remaining rows change.
     */
    private function compareRowsWithStoredData(): void
    {
        $this->pdo->exec(<<<'SQL'
            UPDATE import_rows
            SET action = 'skip', reason = 'stale_source', problem = 'older than the stored enrolment'
            FROM people
            JOIN enrolments ON enrolments.person_id = people.id
            WHERE import_rows.action IS NULL
              AND people.email = import_rows.email
              AND enrolments.course_code = import_rows.course_code
              AND import_rows.source_updated_at < enrolments.source_updated_at
            SQL);

        $this->pdo->exec(<<<'SQL'
            WITH newest_per_person AS (
                SELECT DISTINCT ON (email) line
                FROM import_rows
                WHERE action IS NULL
                ORDER BY email, source_updated_at DESC, line
            ),
            compared AS (
                SELECT r.line,
                       e.person_id IS NULL AS is_new,
                       names.supplied,
                       array_remove(ARRAY[
                           CASE WHEN names.supplied AND r.first_name <> p.first_name THEN 'first_name' END,
                           CASE WHEN names.supplied AND r.last_name <> p.last_name THEN 'last_name' END,
                           CASE WHEN r.role <> e.role THEN 'role' END,
                           CASE WHEN r.starts_at <> e.starts_at THEN 'starts_at' END,
                           CASE WHEN r.ends_at <> e.ends_at THEN 'ends_at' END,
                           CASE WHEN r.status <> e.status THEN 'status' END,
                           CASE WHEN r.source_updated_at <> e.source_updated_at THEN 'source_updated_at' END
                       ], NULL) AS changes
                FROM import_rows r
                LEFT JOIN newest_per_person newest ON newest.line = r.line
                LEFT JOIN people p ON p.email = r.email
                LEFT JOIN enrolments e ON e.person_id = p.id AND e.course_code = r.course_code
                CROSS JOIN LATERAL (
                    SELECT newest.line IS NOT NULL
                        AND (p.id IS NULL OR r.source_updated_at >= p.source_updated_at) AS supplied
                ) names
                WHERE r.action IS NULL
            )
            UPDATE import_rows
            SET action = CASE WHEN is_new THEN 'create'
                              WHEN compared.changes <> '{}' THEN 'update'
                              ELSE 'unchanged' END,
                reason = 'ok',
                supplies_name = compared.supplied,
                changes = CASE WHEN is_new THEN '{}' ELSE compared.changes END
            FROM compared
            WHERE compared.line = import_rows.line
            SQL);
    }

    /**
     * D1: stored enrolments that no row of the file mentions, and why some are kept anyway.
     */
    private function findRemovals(): void
    {
        $this->pdo->exec(<<<'SQL'
            WITH file AS (
                SELECT max(source_updated_at) AS newest FROM import_rows
            ),
            blocks_all AS (
                SELECT line, problem FROM import_rows WHERE course_code IS NULL ORDER BY line LIMIT 1
            ),
            blocks_course AS (
                SELECT DISTINCT ON (course_code) course_code, line, problem
                FROM import_rows
                WHERE email IS NULL AND course_code IS NOT NULL
                ORDER BY course_code, line
            )
            INSERT INTO import_removals (person_id, email, course_code, role, newer_than_file, skipped_because)
            SELECT p.id,
                   p.email,
                   e.course_code,
                   e.role,
                   coalesce(e.source_updated_at > file.newest, false),
                   CASE WHEN e.source_updated_at > file.newest
                            THEN 'the stored enrolment is newer than every row in the file'
                        WHEN blocks_all.line IS NOT NULL
                            THEN format('line %s: %s', blocks_all.line, blocks_all.problem)
                        WHEN file.newest IS NULL
                            THEN 'no row in the file has a readable source_updated_at'
                        WHEN blocks_course.line IS NOT NULL
                            THEN format('line %s: %s', blocks_course.line, blocks_course.problem) END
            FROM enrolments e
            JOIN people p ON p.id = e.person_id
            CROSS JOIN file
            LEFT JOIN blocks_all ON true
            LEFT JOIN blocks_course ON blocks_course.course_code = e.course_code
            WHERE NOT EXISTS (
                SELECT FROM import_rows r WHERE r.email = p.email AND r.course_code = e.course_code
            )
            SQL);
    }
}
