<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Http;

use EnrolmentSync\Database\Schema;
use EnrolmentSync\Http\Api;
use EnrolmentSync\Http\PreviewStore;
use EnrolmentSync\Http\Request;
use EnrolmentSync\Import\Importer;
use EnrolmentSync\Tests\Support\ApiServer;
use EnrolmentSync\Tests\Support\EnrolmentCsv;
use EnrolmentSync\Tests\Support\HttpResult;
use EnrolmentSync\Tests\Support\IsolatedSchema;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ApiTest extends TestCase
{
    private const string SAMPLE = __DIR__ . '/../../sample/enrolments_sample.csv';

    private const string NO_PREVIEW = 'This preview does not exist or has expired. '
        . 'Previews are kept for 24 hours. Upload the file again';

    private IsolatedSchema $schema;
    private string $folder;

    /** @var list<ApiServer> */
    private array $servers = [];

    protected function setUp(): void
    {
        $this->schema = IsolatedSchema::create();
        Schema::create($this->schema->pdo);
        $this->folder = sys_get_temp_dir() . '/api-' . bin2hex(random_bytes(8));
        mkdir($this->folder);
    }

    protected function tearDown(): void
    {
        array_map(static fn (ApiServer $server) => $server->stop(), $this->servers);

        foreach (glob("{$this->folder}/*/*") ?: [] as $file) {
            unlink($file);
        }

        foreach (glob("{$this->folder}/*") ?: [] as $entry) {
            is_dir($entry) ? rmdir($entry) : unlink($entry);
        }

        rmdir($this->folder);
        $this->schema->drop();
    }

    public function testPreviewsAnUploadedFile(): void
    {
        $result = $this->server()->upload(self::SAMPLE, 'enrolments_sample.csv');

        self::assertSame(201, $result->status);
        self::assertSame('application/json', $result->contentType);
        $preview = $result->json();
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $preview['id']);
        self::assertSame('enrolments_sample.csv', $preview['file_name']);
        self::assertNull($preview['warning']);
        self::assertSame(36, $preview['total']);
        self::assertSame([
            ['action' => 'conflict', 'reason' => 'role_conflict_in_file', 'count' => 2],
            ['action' => 'create', 'reason' => 'ok', 'count' => 32],
            ['action' => 'skip', 'reason' => 'invalid_email', 'count' => 1],
            ['action' => 'skip', 'reason' => 'missing_field', 'count' => 1],
        ], $preview['counts']);
        self::assertSame(['removed' => 0, 'skipped' => 0], $preview['removals']);
        self::assertSame([
            'line' => 10,
            'action' => 'skip',
            'reason' => 'missing_field',
            'name' => null,
            'email' => 'user10@example.com',
            'course_code' => 'BIO150',
            'role' => null,
            'changes' => [],
            'problem' => 'no value for last_name',
        ], $preview['rows']['items'][9]);
        self::assertSame(0, $this->enrolmentCount());
    }

    #[TestWith(['', 36, 50, 1])]
    #[TestWith(['?per_page=10&page=2', 36, 10, 11])]
    #[TestWith(['?per_page=10&page=4', 36, 6, 31])]
    #[TestWith(['?per_page=10&page=5', 36, 0, null])]
    #[TestWith(['?action=conflict', 2, 2, 15])]
    #[TestWith(['?reason=missing_field', 1, 1, 10])]
    #[TestWith(['?action=skip&reason=invalid_email', 1, 1, 5])]
    #[TestWith(['?action=skip&reason=ok', 0, 0, null])]
    #[TestWith(['?action=create&per_page=5&page=2', 32, 5, 7])]
    public function testPagesAndFiltersRows(string $query, int $total, int $count, ?int $firstLine): void
    {
        $server = $this->server();
        $id = $server->upload(self::SAMPLE)->json()['id'];

        $result = $server->get("/api/previews/{$id}/rows{$query}");

        self::assertSame(200, $result->status);
        self::assertSame($total, $result->json()['total']);
        self::assertCount(min($count, $total), $result->json()['items']);
        self::assertSame($firstLine, $result->json()['items'][0]['line'] ?? null);
    }

    public function testShowsNameAndRoleOfEveryRowThatPassedValidation(): void
    {
        $rows = $this->server()->upload($this->file(
            EnrolmentCsv::row('ann@example.com', 'A1', 'Student', updated: '2026-02-11', name: "  ann ,O'BRIEN"),
            EnrolmentCsv::row('ann@example.com', 'A1', 'student', updated: '2026-02-11', name: 'Ann,Other'),
            EnrolmentCsv::row('ann@example.com', 'A1', 'student', updated: '2026-02-10', name: 'Ann,Older'),
            EnrolmentCsv::row('bob@example.com', 'B1', 'student', name: 'Bob,Lee'),
            EnrolmentCsv::row('bob@example.com', 'B1', 'teacher', name: 'Bob,Lee'),
            EnrolmentCsv::row('cat@example', 'C1', 'student', name: 'Cat,Lee'),
        ))->json()['rows']['items'];

        self::assertSame([
            ['ok', "Ann O'Brien", 'student'],
            ['duplicate_in_file', 'Ann Other', 'student'],
            ['stale_source', 'Ann Older', 'student'],
            ['role_conflict_in_file', 'Bob Lee', 'student'],
            ['role_conflict_in_file', 'Bob Lee', 'teacher'],
            ['invalid_email', null, null],
        ], array_map(static fn (array $row): array => [$row['reason'], $row['name'], $row['role']], $rows));
    }

    public function testShowsChangesRemovalsAndTheOlderFileWarning(): void
    {
        $this->store(
            EnrolmentCsv::row('ann@example.com', 'A1', updated: '2026-02-11'),
            EnrolmentCsv::row('bob@example.com', 'B1', updated: '2026-02-11'),
            EnrolmentCsv::row('cat@example.com', 'C1', 'teacher', updated: '2026-02-20'),
        );
        $server = $this->server();

        $preview = $server->upload($this->file(
            EnrolmentCsv::row('ann@example.com', 'A1', 'teacher', 'suspended', updated: '2026-02-11'),
            EnrolmentCsv::row('dan@example.com', 'D1', updated: '2026-02-12'),
        ))->json();

        self::assertSame(
            'This file looks older than data already imported (1 removals skipped).'
                . ' Check you picked the latest export.',
            $preview['warning'],
        );
        self::assertSame(['role', 'status'], $preview['rows']['items'][0]['changes']);
        self::assertSame(['removed' => 1, 'skipped' => 1], $preview['removals']);
        $bob = ['email' => 'bob@example.com', 'course_code' => 'B1', 'role' => 'student', 'skipped_because' => null];
        $cat = [
            'email' => 'cat@example.com',
            'course_code' => 'C1',
            'role' => 'teacher',
            'skipped_because' => 'the stored enrolment is newer than every row in the file',
        ];
        $removals = "/api/previews/{$preview['id']}/removals";
        self::assertSame(
            ['items' => [$bob, $cat], 'page' => 1, 'per_page' => 50, 'total' => 2],
            $server->get($removals)->json(),
        );
        self::assertSame([$bob], $server->get("{$removals}?status=removed")->json()['items']);
        self::assertSame([$cat], $server->get("{$removals}?status=skipped")->json()['items']);
    }

    public function testAppliesAPreview(): void
    {
        $server = $this->server();
        $id = $server->upload(self::SAMPLE, 'monday.csv')->json()['id'];

        $result = $server->post("/api/previews/{$id}/apply");

        self::assertSame(200, $result->status);
        self::assertTrue($result->json()['applied']);
        self::assertSame(36, $result->json()['total']);
        self::assertSame(32, $this->enrolmentCount());
        self::assertSame('monday.csv', $this->schema->pdo->query('SELECT file_name FROM import_runs')->fetchColumn());
    }

    public function testRefusesToApplyWhenTheDataChangedSinceThePreview(): void
    {
        $server = $this->server();
        $id = $server->upload($this->file(EnrolmentCsv::row('ann@example.com', role: 'teacher')))->json()['id'];
        $this->store(EnrolmentCsv::row('ann@example.com', role: 'student'));

        $result = $server->post("/api/previews/{$id}/apply");

        $this->assertError($result, 409, 'preview_outdated', 'data changed since your preview, preview again');
        self::assertSame('student', $this->schema->pdo->query('SELECT role FROM enrolments')->fetchColumn());
    }

    public function testRefusesToApplyWhenOnlyARemovalChangedSinceThePreview(): void
    {
        $server = $this->server();
        $this->store(EnrolmentCsv::row('ann@example.com'));
        $id = $server->upload($this->file(EnrolmentCsv::row('ann@example.com')))->json()['id'];
        $this->store(EnrolmentCsv::row('ann@example.com'), EnrolmentCsv::row('bob@example.com'));

        $result = $server->post("/api/previews/{$id}/apply");

        $this->assertError($result, 409, 'preview_outdated', 'data changed since your preview, preview again');
        self::assertSame(2, $this->enrolmentCount());
    }

    public function testRefusesAnUploadedFileThatChangedSinceThePreview(): void
    {
        $server = $this->server();
        $id = $server->upload($this->file(EnrolmentCsv::row('ann@example.com')))->json()['id'];
        EnrolmentCsv::write("{$this->folder}/{$id}/source.csv", EnrolmentCsv::row('bob@example.com'));
        $message = 'the uploaded file changed since your preview, preview again';

        $this->assertError($server->post("/api/previews/{$id}/apply"), 409, 'file_changed', $message);
        $this->assertError($server->get("/api/previews/{$id}/rejects.csv"), 409, 'file_changed', $message);
        self::assertSame(0, $this->enrolmentCount());
    }

    public function testDownloadsTheRejectedRowsWithTheirOriginalColumns(): void
    {
        $server = $this->server();
        $path = "{$this->folder}/upload.csv";
        $dates = '2026-03-11T09:00,2026-11-11T17:00,active,2026-02-11T08:00';
        file_put_contents($path, implode("\n", [
            "Email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at,Notes",
            "ann@example.com,Ann,Lee,A1,student,{$dates},fine",
            " BOB@example ,Bob,\"Lee, Jr\",A1,student,{$dates},\"two\nlines\"",
            "cat@example.com,Ren\xE9,Lee,A1,student,{$dates},",
            'dan@example.com,Dan',
            "eve@example.com,Eve,Lee, Jr,A1,student,{$dates},note",
            "fay@example.com,Fay,Lee,A1,student,{$dates},\"never closed",
            "gus@example.com,Gus,Lee,A1,student,{$dates},",
            "gus@example.com,Gus,Lee,A1,teacher,{$dates},",
        ]));
        $id = $server->upload($path)->json()['id'];

        $result = $server->get("/api/previews/{$id}/rejects.csv");

        self::assertSame(200, $result->status);
        self::assertSame('text/csv; charset=utf-8', $result->contentType);
        $conflict = 'the file gives this person different roles in this course';
        $blank = array_fill(0, 8, '');
        $values = ['2026-03-11T09:00', '2026-11-11T17:00', 'active', '2026-02-11T08:00'];
        self::assertSame([
            ['Email', 'first_name', 'last_name', 'course_code', 'role', 'starts_at', 'ends_at', 'status',
                'source_updated_at', 'Notes', 'line', 'action', 'reason', 'problem'],
            [' BOB@example ', 'Bob', 'Lee, Jr', 'A1', 'student', ...$values, "two\nlines",
                '2', 'skip', 'invalid_email', 'invalid email "BOB@example"'],
            ['cat@example.com', 'Ren?', 'Lee', 'A1', 'student', ...$values, '',
                '3', 'skip', 'missing_field', 'not valid UTF-8'],
            ['dan@example.com', 'Dan', ...$blank,
                '4', 'skip', 'missing_field', 'expected 10 fields, found 2'],
            ['eve@example.com', 'Eve', 'Lee', ' Jr', 'A1', 'student', $values[0], $values[1], 'active',
                '2026-02-11T08:00,note', '5', 'skip', 'missing_field', 'expected 10 fields, found 11'],
            ['fay@example.com', 'Fay', 'Lee', 'A1', 'student', ...$values, 'never closed',
                '6', 'skip', 'missing_field', 'a quote is not closed'],
            ['gus@example.com', 'Gus', 'Lee', 'A1', 'student', ...$values, '',
                '7', 'conflict', 'role_conflict_in_file', $conflict],
            ['gus@example.com', 'Gus', 'Lee', 'A1', 'teacher', ...$values, '',
                '8', 'conflict', 'role_conflict_in_file', $conflict],
        ], $this->parseCsv($result->body));
    }

    public function testInvalidUtf8NeverBreaksTheJson(): void
    {
        $server = $this->server();
        $file = $this->file(
            "ann@example.com,Ren\xE9,Lee,A1,student,s,e,active,u",
            EnrolmentCsv::row('bob@example.com'),
        );

        $result = $server->upload($file, "caf\xE9.csv");

        self::assertSame(201, $result->status);
        self::assertTrue(mb_check_encoding($result->body, 'UTF-8'));
        self::assertSame('caf�.csv', $result->json()['file_name']);
        self::assertSame(
            ['line' => 1, 'action' => 'skip', 'reason' => 'missing_field', 'name' => null, 'email' => null,
                'course_code' => null, 'role' => null, 'changes' => [], 'problem' => 'not valid UTF-8'],
            $result->json()['rows']['items'][0],
        );
        $id = $result->json()['id'];
        self::assertSame(200, $server->post("/api/previews/{$id}/apply")->status);
    }

    public function testRejectsAFileThatCannotBeImported(): void
    {
        $result = $this->server()->upload($this->file());

        $this->assertError($result, 422, 'invalid_file', 'The file has a header but no data rows');
        self::assertSame([], glob("{$this->folder}/*", GLOB_ONLYDIR), 'Nothing of the upload is kept');
    }

    public function testAPreviewExpiresAfter24Hours(): void
    {
        $server = $this->server();
        $expired = $server->upload(self::SAMPLE)->json()['id'];
        $recent = $server->upload(self::SAMPLE)->json()['id'];
        $unfinished = str_repeat('a', 32);
        mkdir("{$this->folder}/{$unfinished}");
        mkdir("{$this->folder}/not-a-preview");
        touch("{$this->folder}/{$expired}", time() - 24 * 3600);
        touch("{$this->folder}/{$unfinished}", time() - 24 * 3600);
        touch("{$this->folder}/not-a-preview", time() - 24 * 3600);
        touch("{$this->folder}/{$recent}", time() - 24 * 3600 + 60);

        foreach (['rows', 'removals', 'rejects.csv'] as $part) {
            $result = $server->get("/api/previews/{$expired}/{$part}");
            $this->assertError($result, 404, 'preview_not_found', self::NO_PREVIEW);
        }

        $this->assertError($server->post("/api/previews/{$expired}/apply"), 404, 'preview_not_found', self::NO_PREVIEW);
        self::assertSame(200, $server->get("/api/previews/{$recent}/rows")->status);

        $new = $server->upload(self::SAMPLE)->json()['id'];

        self::assertEqualsCanonicalizing(
            [$recent, $new, 'not-a-preview'],
            array_map(basename(...), glob("{$this->folder}/*") ?: []),
        );
    }

    public function testExplainsAMissingOrTooLargeUpload(): void
    {
        $missing = 'Send the CSV as a multipart field named "file"';
        $this->assertError($this->server()->post('/api/previews'), 400, 'file_missing', $missing);
        $this->assertError($this->server()->upload(self::SAMPLE, field: 'csv'), 400, 'file_missing', $missing);

        $tooLarge = 'The file is larger than the limit of 1K';
        $file = $this->server(['upload_max_filesize' => '1K']);
        $this->assertError($file->upload(self::SAMPLE), 413, 'file_too_large', $tooLarge);
        $body = $this->server(['upload_max_filesize' => '1K', 'post_max_size' => '2K']);
        $this->assertError($body->upload(self::SAMPLE), 413, 'file_too_large', $tooLarge);
    }

    public function testExplainsWrongAddressesAndParameters(): void
    {
        $server = $this->server();
        $id = $server->upload(self::SAMPLE)->json()['id'];
        $unknown = str_repeat('0', 32);
        $noPreview = self::NO_PREVIEW;

        $this->assertError($server->get('/'), 404, 'not_found', 'There is nothing at this address');
        $this->assertError($server->get("/api/previews/{$unknown}/rows"), 404, 'preview_not_found', $noPreview);
        $this->assertError($server->get('/api/previews/..%2f..%2fetc/rows'), 404, 'preview_not_found', $noPreview);
        $this->assertError($server->get('/api/previews'), 405, 'method_not_allowed', 'Use POST for this address');
        $this->assertError(
            $server->post("/api/previews/{$id}/rows"),
            405,
            'method_not_allowed',
            'Use GET for this address',
        );

        foreach (
            [
                'action=delete' => 'action must be one of: create, update, unchanged, skip, conflict',
                'action[]=skip' => 'action must be one of: create, update, unchanged, skip, conflict',
                'page=0' => 'page must be a whole number from 1',
                'per_page=501' => 'per_page must be a whole number from 1 to 500',
                'per_page=many' => 'per_page must be a whole number from 1 to 500',
            ] as $query => $message
        ) {
            $result = $server->get("/api/previews/{$id}/rows?{$query}");
            $this->assertError($result, 400, 'invalid_parameter', $message);
        }
    }

    public function testExplainsDatabaseProblemsWithoutDetails(): void
    {
        $unreachable = ApiServer::start(['DB_PORT' => '1'] + $this->environment());
        $this->servers[] = $unreachable;
        $this->assertError(
            $unreachable->upload(self::SAMPLE),
            503,
            'database_unavailable',
            "The database can't be reached. Try again later",
        );

        $this->schema->pdo->exec('DROP TABLE import_runs');
        $this->assertError(
            $this->server()->upload(self::SAMPLE),
            500,
            'not_set_up',
            "The tables don't exist yet. Run: php bin/sync create-schema",
        );
    }

    public function testTwoAppliesAtTheSameTimeAndAnotherRequestInBetween(): void
    {
        $server = $this->server();
        $one = $server->upload(self::SAMPLE)->json()['id'];
        $other = $server->upload(self::SAMPLE)->json()['id'];
        $pdo = $this->schema->pdo;
        $pdo->query('SELECT pg_advisory_lock(' . Importer::LOCK_KEY . ')');
        $waiting = null;
        $meanwhile = null;

        $results = $server->postTogether(
            ["/api/previews/{$one}/apply", "/api/previews/{$other}/apply"],
            static function () use ($server, $pdo, $one, &$waiting, &$meanwhile): void {
                $count = $pdo->prepare("SELECT count(*) FROM pg_locks WHERE locktype = 'advisory' AND NOT granted");

                for ($attempt = 0; $attempt < 500 && $waiting !== 2; $attempt++) {
                    usleep(20_000);
                    $count->execute();
                    $waiting = $count->fetchColumn();
                }

                $meanwhile = $server->get("/api/previews/{$one}/rows")->status;
                $pdo->query('SELECT pg_advisory_unlock(' . Importer::LOCK_KEY . ')');
            },
        );

        self::assertSame(2, $waiting, 'Both applies should have waited for the lock');
        self::assertSame(200, $meanwhile, 'Other requests should still be answered');
        // The first one stored everything, so the second no longer does what was previewed.
        $statuses = array_column($results, 'status');
        sort($statuses);
        self::assertSame([200, 409], $statuses);
        self::assertSame(32, $this->enrolmentCount());
    }

    public function testSaysSoWhenAnotherImportKeepsRunning(): void
    {
        $id = $this->server()->upload(self::SAMPLE)->json()['id'];
        $other = $this->schema->connect();
        $other->query('SELECT pg_advisory_lock(' . Importer::LOCK_KEY . ')');
        $api = new Api($this->schema->connect(...), new PreviewStore($this->folder), maxWaitInSeconds: 1);

        $response = $api->handle(new Request('POST', "/api/previews/{$id}/apply"));

        self::assertSame(503, $response->status);
        self::assertSame('30', $response->headers['Retry-After']);
        $this->expectOutputString(
            '{"error":{"code":"import_busy","message":"another import is running, try again"}}' . "\n",
        );
        $response->send();
    }

    /**
     * @param array<string, string> $settings
     */
    private function server(array $settings = []): ApiServer
    {
        return $this->servers[] = ApiServer::start($this->environment(), $settings);
    }

    /**
     * @return array<string, string>
     */
    private function environment(): array
    {
        return ['UPLOADS_DIR' => $this->folder] + $this->schema->environment();
    }

    private function file(string ...$records): string
    {
        $path = "{$this->folder}/upload.csv";
        EnrolmentCsv::write($path, ...$records);

        return $path;
    }

    private function store(string ...$records): void
    {
        new Importer($this->schema->pdo)->apply($this->file(...$records), static function (): void {
        });
    }

    private function enrolmentCount(): int
    {
        return $this->schema->pdo->query('SELECT count(*) FROM enrolments')->fetchColumn();
    }

    /**
     * @return list<list<string|null>>
     */
    private function parseCsv(string $content): array
    {
        $file = fopen('php://memory', 'w+');
        self::assertIsResource($file);
        fwrite($file, $content);
        rewind($file);
        $records = [];

        while (($record = fgetcsv($file, null, ',', '"', '')) !== false) {
            $records[] = $record;
        }

        return $records;
    }

    private function assertError(HttpResult $result, int $status, string $code, string $message): void
    {
        self::assertSame(['error' => ['code' => $code, 'message' => $message]], $result->json());
        self::assertSame($status, $result->status);
        self::assertSame('application/json', $result->contentType);
    }
}
