<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Import;

use EnrolmentSync\Database\Schema;
use EnrolmentSync\Import\Importer;
use EnrolmentSync\Tests\Support\IsolatedSchema;
use PDOException;
use PHPUnit\Framework\TestCase;

final class ImporterTest extends TestCase
{
    private const string SAMPLE = __DIR__ . '/../../sample/enrolments_sample.csv';

    private IsolatedSchema $schema;

    protected function setUp(): void
    {
        $this->schema = IsolatedSchema::create();
        Schema::create($this->schema->pdo);
    }

    protected function tearDown(): void
    {
        $this->schema->drop();
    }

    public function testAPreviewWritesNothing(): void
    {
        new Importer($this->schema->pdo)->preview(self::SAMPLE, static function (): void {
        });

        self::assertSame(0, $this->schema->pdo->query(
            'SELECT (SELECT count(*) FROM people) + (SELECT count(*) FROM enrolments)
                  + (SELECT count(*) FROM import_runs)',
        )->fetchColumn());
        self::assertFalse($this->schema->pdo->inTransaction());
    }

    public function testPostgresRefusesAWriteDuringAPreview(): void
    {
        $this->expectException(PDOException::class);
        $this->expectExceptionMessage('cannot execute DELETE in a read-only transaction');

        new Importer($this->schema->pdo)->preview(self::SAMPLE, function (): void {
            $this->schema->pdo->exec('DELETE FROM enrolments');
        });
    }
}
