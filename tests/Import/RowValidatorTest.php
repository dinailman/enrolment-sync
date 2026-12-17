<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Import;

use EnrolmentSync\Csv\CsvRow;
use EnrolmentSync\Csv\EnrolmentCsvReader;
use EnrolmentSync\Import\Enrolment;
use EnrolmentSync\Import\Reason;
use EnrolmentSync\Import\RejectedRow;
use EnrolmentSync\Import\Role;
use EnrolmentSync\Import\RowValidator;
use EnrolmentSync\Import\Status;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class RowValidatorTest extends TestCase
{
    private const array VALID = [
        'email' => 'ann@example.com',
        'first_name' => 'Ann',
        'last_name' => 'Lee',
        'course_code' => 'ENG120',
        'role' => 'student',
        'starts_at' => '2026-03-11T09:00:00',
        'ends_at' => '2026-11-11T17:00:00',
        'status' => 'active',
        'source_updated_at' => '2026-02-11T08:00:00',
    ];

    public function testNormalisesAValidRow(): void
    {
        $result = $this->validate([
            'email' => " Ann.Lee@Example.COM\u{A0}",
            'first_name' => ' ann ',
            'last_name' => "O'BRIEN",
            'course_code' => ' Eng120 ',
            'role' => 'Teacher',
            'starts_at' => ' 2026-03-11T09:00:00 ',
            'status' => ' SUSPENDED',
        ]);

        self::assertInstanceOf(Enrolment::class, $result);
        self::assertSame('ann.lee@example.com', $result->email);
        self::assertSame('Ann', $result->firstName);
        self::assertSame("O'Brien", $result->lastName);
        self::assertSame('Eng120', $result->courseCode);
        self::assertSame(Role::Teacher, $result->role);
        self::assertSame(Status::Suspended, $result->status);
        self::assertSame('2026-03-10T20:00:00+00:00', $result->startsAt->format(DATE_ATOM));
        self::assertSame('2026-11-11T04:00:00+00:00', $result->endsAt->format(DATE_ATOM));
        self::assertSame('2026-02-10T19:00:00+00:00', $result->sourceUpdatedAt->format(DATE_ATOM));
    }

    public function testOnlyLines5And10OfTheSampleAreRejected(): void
    {
        $rejected = [];

        foreach (new EnrolmentCsvReader(dirname(__DIR__, 2) . '/sample/enrolments_sample.csv')->rows() as $row) {
            $result = RowValidator::validate($row);

            if ($result instanceof RejectedRow) {
                $rejected[$row->line] = [$result->reason, $result->problem];
            }
        }

        self::assertSame([
            5 => [Reason::InvalidEmail, 'invalid email "john@example.com@example.com"'],
            10 => [Reason::MissingField, 'no value for last_name'],
        ], $rejected);
    }

    #[DataProvider('requiredColumns')]
    public function testEveryColumnIsRequired(string $column): void
    {
        $this->assertRejected(Reason::MissingField, "no value for {$column}", [$column => " \u{A0}"]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function requiredColumns(): iterable
    {
        foreach (array_keys(self::VALID) as $column) {
            yield $column => [$column];
        }
    }

    public function testNamesEveryEmptyColumn(): void
    {
        $this->assertRejected(
            Reason::MissingField,
            'no value for first_name, status',
            ['first_name' => '', 'status' => ''],
        );
    }

    #[TestWith(['role', 'admin'])]
    #[TestWith(['role', 'tutor'])]
    #[TestWith(['status', 'deleted'])]
    public function testAnUnknownRoleOrStatusIsAMissingField(string $column, string $value): void
    {
        $this->assertRejected(Reason::MissingField, "unknown {$column} \"{$value}\"", [$column => $value]);
    }

    #[TestWith(['john@example.com@example.com'])]
    #[TestWith(['"john@home"@example.com'])]
    #[TestWith(['john.example.com'])]
    #[TestWith(['john@'])]
    #[TestWith(['@example.com'])]
    #[TestWith(['john@example'])]
    #[TestWith(['john@example,com'])]
    #[TestWith(['john smith@example.com'])]
    #[TestWith(['john..smith@example.com'])]
    public function testRejectsAnInvalidEmail(string $email): void
    {
        $this->assertRejected(Reason::InvalidEmail, "invalid email \"{$email}\"", ['email' => $email]);
    }

    #[TestWith(["o'brien+moodle@mail.example.ac.nz"])]
    #[TestWith(['a_b-c.d@example.com'])]
    public function testAcceptsUnusualButValidEmails(string $email): void
    {
        self::assertInstanceOf(Enrolment::class, $this->validate(['email' => $email]));
    }

    #[TestWith(['starts_at'])]
    #[TestWith(['ends_at'])]
    #[TestWith(['source_updated_at'])]
    public function testRejectsABadDateInAnyDateColumn(string $column): void
    {
        $this->assertRejected(
            Reason::BadDate,
            "invalid {$column} \"2026-02-30T09:00:00\"",
            [$column => '2026-02-30T09:00:00'],
        );
    }

    public function testAnEnrolmentMayNotEndBeforeItStarts(): void
    {
        $this->assertRejected(
            Reason::EndsBeforeStart,
            'ends_at 2026-03-11T08:59:59 is before starts_at 2026-03-11T09:00:00',
            ['ends_at' => '2026-03-11T08:59:59'],
        );
    }

    public function testAnEnrolmentMayEndWhenItStarts(): void
    {
        self::assertInstanceOf(Enrolment::class, $this->validate(['ends_at' => self::VALID['starts_at']]));
    }

    public function testACourseCodeHasAMaximumLength(): void
    {
        $longest = str_repeat('Ā', 255);

        self::assertInstanceOf(Enrolment::class, $this->validate(['course_code' => $longest]));
        $this->assertRejected(
            Reason::MissingField,
            'course_code is longer than 255 characters',
            ['course_code' => "{$longest}x"],
        );
        self::assertNull($this->rejection(['course_code' => "{$longest}x"])->courseCode);
    }

    public function testReportsOnlyTheFirstProblem(): void
    {
        $endsFirst = ['ends_at' => '2026-01-01T00:00:00'];
        $badDate = ['source_updated_at' => 'yesterday'] + $endsFirst;
        $badEmail = ['email' => 'ann'] + $badDate;
        $badRole = ['role' => 'admin'] + $badEmail;
        $empty = ['last_name' => ''] + $badRole;

        self::assertSame(
            ['ends_before_start', 'bad_date', 'invalid_email', 'missing_field', 'missing_field'],
            array_map(
                fn (array $changes): ?string => $this->rejection($changes)->reason->value,
                [$endsFirst, $badDate, $badEmail, $badRole, $empty],
            ),
        );
    }

    public function testAMalformedRowKeepsItsRealProblem(): void
    {
        $result = RowValidator::validate(CsvRow::malformed(7, 'not valid UTF-8'));

        self::assertEquals(new RejectedRow(Reason::MissingField, 'not valid UTF-8', null, null, null), $result);
    }

    public function testAnEmptyExtraFieldIsHarmlessInAValidRow(): void
    {
        $row = CsvRow::readable(1, self::VALID, 'expected 10 fields, found 11');

        self::assertInstanceOf(Enrolment::class, RowValidator::validate($row));
    }

    public function testValuesShiftedByAnUnquotedCommaAreNotTrusted(): void
    {
        // "Lee, Jr" without quotes moves every later value one column, which pushes out an empty note.
        $path = (string) tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($path, implode(',', array_keys(self::VALID)) . ",notes\n"
            . 'ann@example.com,Ann,Lee, Jr,ENG120,student,2026-03-11T09:00,2026-11-11T17:00,'
            . "active,2026-02-11T08:00,\n");

        $results = array_map(RowValidator::validate(...), iterator_to_array(new EnrolmentCsvReader($path)->rows()));
        unlink($path);

        self::assertEquals(
            [new RejectedRow(Reason::MissingField, 'expected 10 fields, found 11', null, null, null)],
            $results,
        );
    }

    public function testARejectedRowStillSaysWhoseEnrolmentItWas(): void
    {
        $noName = $this->rejection(['email' => 'ANN@example.com', 'last_name' => '']);
        $badEmail = $this->rejection(['email' => 'ann@']);
        $noCourse = $this->rejection(['course_code' => '']);

        self::assertSame(['ann@example.com', 'ENG120'], [$noName->email, $noName->courseCode]);
        self::assertSame([null, 'ENG120'], [$badEmail->email, $badEmail->courseCode]);
        self::assertSame(['ann@example.com', null], [$noCourse->email, $noCourse->courseCode]);
        self::assertSame('2026-02-10T19:00:00+00:00', $noName->sourceUpdatedAt?->format(DATE_ATOM));
        self::assertNull($this->rejection(['source_updated_at' => 'yesterday'])->sourceUpdatedAt);
    }

    /**
     * @param array<string, string> $changes
     */
    private function validate(array $changes): Enrolment|RejectedRow
    {
        return RowValidator::validate(CsvRow::readable(1, array_replace(self::VALID, $changes)));
    }

    /**
     * @param array<string, string> $changes
     */
    private function rejection(array $changes): RejectedRow
    {
        $result = $this->validate($changes);
        self::assertInstanceOf(RejectedRow::class, $result);

        return $result;
    }

    /**
     * @param array<string, string> $changes
     */
    private function assertRejected(Reason $reason, string $problem, array $changes): void
    {
        $rejection = $this->rejection($changes);

        self::assertSame([$reason, $problem], [$rejection->reason, $rejection->problem]);
    }
}
