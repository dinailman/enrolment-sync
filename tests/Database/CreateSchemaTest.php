<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Database;

use EnrolmentSync\Cli\Application;
use EnrolmentSync\Tests\Support\IsolatedSchema;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class CreateSchemaTest extends TestCase
{
    private IsolatedSchema $schema;
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->schema = IsolatedSchema::create();
        $this->pdo = $this->schema->pdo;
        self::assertSame(0, $this->createSchema());
    }

    protected function tearDown(): void
    {
        $this->schema->drop();
    }

    public function testCreatesTheTables(): void
    {
        $tables = $this->pdo->query(
            'SELECT table_name FROM information_schema.tables WHERE table_schema = current_schema() ORDER BY 1',
        )->fetchAll(PDO::FETCH_COLUMN);

        self::assertSame(['enrolments', 'import_runs', 'people'], $tables);
    }

    public function testRunningItAgainKeepsExistingData(): void
    {
        $this->insertPerson('ana@example.com');

        self::assertSame(0, $this->createSchema());
        self::assertSame('ana@example.com', $this->pdo->query('SELECT email FROM people')->fetchColumn());
    }

    public function testAnEmailBelongsToOnePerson(): void
    {
        $this->insertPerson('ana@example.com');

        $this->assertSqlState('23505', fn () => $this->insertPerson('ana@example.com'));
    }

    public function testAPersonHasOneEnrolmentPerCourse(): void
    {
        $person = $this->insertPerson('ana@example.com');
        $this->insertEnrolment($person, role: 'student');

        $this->assertSqlState('23505', fn () => $this->insertEnrolment($person, role: 'teacher'));
    }

    #[TestWith(['admin', 'active'])]
    #[TestWith(['student', 'deleted'])]
    public function testRejectsUnknownRolesAndStatuses(string $role, string $status): void
    {
        $person = $this->insertPerson('ana@example.com');

        $this->assertSqlState('23514', fn () => $this->insertEnrolment($person, $role, $status));
    }

    public function testStoresDatesAsInstants(): void
    {
        $this->insertEnrolment($this->insertPerson('ana@example.com'));

        $startsAt = $this->pdo->query("SELECT starts_at AT TIME ZONE 'UTC' FROM enrolments")->fetchColumn();

        self::assertSame('2026-03-10 20:00:00', $startsAt);
    }

    private function createSchema(): int
    {
        $output = fopen('php://memory', 'w+');
        self::assertIsResource($output);

        return new Application(fn (): PDO => $this->pdo)->run(['create-schema'], $output, $output);
    }

    private function insertPerson(string $email): int
    {
        $statement = $this->pdo->prepare(
            "INSERT INTO people (email, first_name, last_name, source_updated_at)
             VALUES (?, 'Ana', 'Example', '2026-02-11 08:00+13') RETURNING id",
        );
        $statement->execute([$email]);

        return (int) $statement->fetchColumn();
    }

    private function insertEnrolment(int $personId, string $role = 'student', string $status = 'active'): void
    {
        $this->pdo->prepare(
            "INSERT INTO enrolments (person_id, course_code, role, starts_at, ends_at, status, source_updated_at)
             VALUES (?, 'ENG120', ?, '2026-03-11 09:00+13', '2026-11-11 17:00+13', ?, '2026-02-11 08:00+13')",
        )->execute([$personId, $role, $status]);
    }

    private function assertSqlState(string $expected, callable $action): void
    {
        try {
            $action();
        } catch (PDOException $error) {
            self::assertSame($expected, $error->getCode());

            return;
        }

        self::fail("Expected the database to reject this with SQLSTATE {$expected}");
    }
}
