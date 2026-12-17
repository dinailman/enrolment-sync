<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Csv;

use EnrolmentSync\Csv\CsvFileError;
use EnrolmentSync\Csv\CsvRow;
use EnrolmentSync\Csv\EnrolmentCsvReader;
use EnrolmentSync\Tests\Support\BrokenDisk;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class EnrolmentCsvReaderTest extends TestCase
{
    private const string HEADER =
        'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at,notes';

    private const string INCOMPLETE = "The file couldn't be read completely, or it changed while it was being read."
        . ' Nothing was imported.';

    private string $path;

    protected function setUp(): void
    {
        $this->path = (string) tempnam(sys_get_temp_dir(), 'csv');
    }

    protected function tearDown(): void
    {
        unlink($this->path);
    }

    public function testReadsTheSampleFile(): void
    {
        $rows = iterator_to_array(
            new EnrolmentCsvReader(dirname(__DIR__, 2) . '/sample/enrolments_sample.csv')->rows(),
            false,
        );

        self::assertSame(range(1, 36), array_column($rows, 'line'));
        self::assertSame(array_fill(0, 36, null), array_column($rows, 'problem'));
        self::assertSame('john@example.com@example.com', $rows[4]->values['email']);
        self::assertSame('', $rows[9]->values['last_name']);
        self::assertSame([
            'email' => 'user36@example.com',
            'first_name' => 'Aroha',
            'last_name' => 'Garcia',
            'course_code' => 'PHY210',
            'role' => 'student',
            'starts_at' => '2026-03-24T09:00:00',
            'ends_at' => '2026-11-24T17:00:00',
            'status' => 'active',
            'source_updated_at' => '2026-02-24T08:00:00',
        ], $rows[35]->values);
    }

    #[TestWith(["\n"])]
    #[TestWith(["\r\n"])]
    public function testReadsBothLineEndingsWithOrWithoutAFinalOne(string $lineEnding): void
    {
        $withoutFinal = implode($lineEnding, [
            'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at',
            'a@example.com,Ann,Lee,ENG120,student,s,e,active,first',
            'b@example.com,Bob,Lee,ENG120,student,s,e,active,second',
        ]);

        foreach ([$withoutFinal, $withoutFinal . $lineEnding] as $content) {
            $rows = $this->read($content);

            self::assertSame(['first', 'second'], $this->column($rows, 'source_updated_at'));
        }
    }

    #[TestWith([','])]
    #[TestWith([';'])]
    #[TestWith(["\t"])]
    public function testDetectsTheDelimiter(string $delimiter): void
    {
        $record = ['a@example.com', 'Ann', 'Lee', 'ENG120', 'student', 's', 'e', 'active', 'u', "\"all: , ; \t\""];
        $rows = $this->read(
            str_replace(',', $delimiter, self::HEADER) . "\n" . implode($delimiter, $record) . "\n",
        );

        self::assertNull($rows[0]->problem);
        self::assertSame(['a@example.com'], $this->column($rows, 'email'));
        self::assertSame(['active'], $this->column($rows, 'status'));
    }

    public function testFindsColumnsByNameInAnyOrderAndIgnoresUnknownOnes(): void
    {
        $rows = $this->read(
            "\xEF\xBB\xBF\"Status\", EMAIL ,campus,source_updated_at,ends_at,"
            . "starts_at,role,Course_Code,last_name,first_name\n"
            . "active,a@example.com,North,u,e,s,student,ENG120,Lee,Ann\n",
        );

        self::assertSame([
            'email' => 'a@example.com',
            'first_name' => 'Ann',
            'last_name' => 'Lee',
            'course_code' => 'ENG120',
            'role' => 'student',
            'starts_at' => 's',
            'ends_at' => 'e',
            'status' => 'active',
            'source_updated_at' => 'u',
        ], $rows[0]->values);
    }

    public function testAMultiLineFieldIsPartOfOneRecord(): void
    {
        $rows = $this->readRecords(
            $this->record('a@example.com'),
            $this->record('b@example.com', "\"first line\nsecond \"\"quoted\"\" line\n\nlast line\""),
            $this->record('c@example.com'),
        );

        self::assertSame([1, 2, 3], array_column($rows, 'line'));
        self::assertSame(['a@example.com', 'b@example.com', 'c@example.com'], $this->column($rows, 'email'));
    }

    public function testQuotedFieldsCanHoldDelimitersAndQuotes(): void
    {
        $rows = $this->readRecords('a@example.com,"Ann ""Annie""","Lee, Jr",ENG120,student,s,e,active,u,');

        self::assertSame('Ann "Annie"', $rows[0]->values['first_name']);
        self::assertSame('Lee, Jr', $rows[0]->values['last_name']);
    }

    public function testBlankLinesAreNotRecords(): void
    {
        $rows = $this->readRecords('', $this->record('a@example.com'), '', '  ', $this->record('b@example.com'), '');

        self::assertSame([1, 2], array_column($rows, 'line'));
        self::assertSame(['a@example.com', 'b@example.com'], $this->column($rows, 'email'));
    }

    #[TestWith(['a@example.com,Ann,Lee', 'expected 10 fields, found 3'])]
    #[TestWith(['a@example.com,Ann,Lee,Jr,ENG120,student,s,e,active,u,note', 'expected 10 fields, found 11'])]
    #[TestWith(["a@example.com,Ren\xE9,Lee,ENG120,student,s,e,active,u,", 'not valid UTF-8'])]
    #[TestWith(["a@example.com,A\0nn,Lee,ENG120,student,s,e,active,u,", 'contains a NUL character'])]
    public function testReportsAMalformedRowAndCarriesOn(string $record, string $problem): void
    {
        $rows = $this->readRecords($this->record('first@example.com'), $record, $this->record('last@example.com'));

        self::assertSame([1, 2, 3], array_column($rows, 'line'));
        self::assertSame([null, $problem, null], array_column($rows, 'problem'));
        self::assertSame([], $rows[1]->values);
        self::assertSame('last@example.com', $rows[2]->values['email']);
    }

    public function testIgnoresEmptyExtraFieldsAtTheEndOfARow(): void
    {
        $rows = $this->readRecords(
            $this->record('a@example.com') . ',,',
            $this->record('b@example.com') . ', ,""',
            $this->record('c@example.com') . ',,x',
        );

        self::assertSame([null, null, 'expected 10 fields, found 12'], array_column($rows, 'problem'));
        self::assertSame(['a@example.com', 'b@example.com'], $this->column(array_slice($rows, 0, 2), 'email'));
    }

    public function testReportsAnEndlessLineAndCarriesOn(): void
    {
        $rows = $this->readRecords(
            $this->record('a@example.com', str_repeat('x', 200_000)),
            $this->record('b@example.com'),
        );

        self::assertSame(['line is too long', null], array_column($rows, 'problem'));
        self::assertSame('b@example.com', $rows[1]->values['email']);
    }

    /**
     * @param list<string> $recordsAfter
     */
    #[DataProvider('recordsAfterAnUnclosedQuote')]
    public function testAnUnclosedQuoteOnlyAffectsItsOwnRow(array $recordsAfter): void
    {
        $rows = $this->readRecords(
            $this->record('first@example.com'),
            $this->record('broken@example.com', '"never closed'),
            ...$recordsAfter,
        );

        $count = count($recordsAfter);
        self::assertSame(range(1, $count + 2), array_column($rows, 'line'));
        self::assertSame(
            [null, 'a quote is not closed', ...array_fill(0, $count, null)],
            array_column($rows, 'problem'),
        );
        self::assertSame(
            array_map(static fn (string $record): string => explode(',', $record)[0], $recordsAfter),
            $this->column(array_slice($rows, 2), 'email'),
        );
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function recordsAfterAnUnclosedQuote(): iterable
    {
        $plain = array_map(
            static fn (int $n): string => self::record("user{$n}@example.com"),
            range(1, 1_000),
        );

        yield 'no quote after it' => [array_slice($plain, 0, 3)];
        yield 'more rows than one record may hold' => [$plain];
        // The next opening quote looks like the missing closing one, and the field count still adds up.
        yield 'same column quoted in a later row' => [
            [$plain[0], $plain[1], self::record('quoted@example.com', '"fine"'), $plain[2]],
        ];
        yield 'other column quoted in a later row' => [
            [$plain[0], 'quoted@example.com,"Ann",Lee,ENG120,student,s,e,active,u,', $plain[1]],
        ];
    }

    #[DataProvider('unusableFiles')]
    public function testRejectsAnUnusableFile(string $content, string $message): void
    {
        $this->expectExceptionObject(new CsvFileError($message));

        $this->read($content);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unusableFiles(): iterable
    {
        yield 'empty' => ['', 'The file is empty'];
        yield 'only a byte order mark and blank lines' => ["\xEF\xBB\xBF\r\n\r\n", 'The file is empty'];
        yield 'header only' => [self::HEADER . "\r\n\r\n", 'The file has a header but no data rows'];
        yield 'missing columns' => [
            "email,first_name,last_name,course_code,starts_at,ends_at,source_updated_at\nx",
            'The header is missing these columns: role, status',
        ];
        yield 'repeated column' => [
            self::HEADER . ",Email\nx",
            'The header has these columns more than once: email',
        ];
        yield 'UTF-16 little endian' => [
            "\xFF\xFE" . mb_convert_encoding(self::HEADER, 'UTF-16LE', 'UTF-8'),
            'The file is UTF-16. Please export it as UTF-8',
        ];
        yield 'UTF-16 big endian' => [
            "\xFE\xFF" . mb_convert_encoding(self::HEADER, 'UTF-16BE', 'UTF-8'),
            'The file is UTF-16. Please export it as UTF-8',
        ];
    }

    public function testRejectsAMissingFile(): void
    {
        $this->expectExceptionObject(new CsvFileError('File not found: /no/such/file.csv'));

        new EnrolmentCsvReader('/no/such/file.csv')->rows()->current();
    }

    public function testRejectsADirectory(): void
    {
        $this->expectExceptionObject(new CsvFileError("File can't be read: " . __DIR__));

        new EnrolmentCsvReader(__DIR__)->rows()->current();
    }

    public function testDoesNotMistakeAReadErrorForTheEndOfTheFile(): void
    {
        $firstRow = self::HEADER . "\n" . self::record('a@example.com') . "\n";
        $path = BrokenDisk::file($firstRow . self::record('b@example.com') . "\n", failsAt: strlen($firstRow));
        $this->expectExceptionObject(new CsvFileError(self::INCOMPLETE));

        iterator_to_array(new EnrolmentCsvReader($path)->rows(), false);
    }

    public function testRejectsAFileThatGrowsWhileItIsRead(): void
    {
        file_put_contents($this->path, self::HEADER . "\n" . self::record('a@example.com') . "\n");
        $rows = new EnrolmentCsvReader($this->path)->rows();
        self::assertSame(1, $rows->current()->line);
        file_put_contents($this->path, self::record('b@example.com'), FILE_APPEND);
        $this->expectExceptionObject(new CsvFileError(self::INCOMPLETE));

        while ($rows->valid()) {
            $rows->next();
        }
    }

    private static function record(string $email, string $notes = ''): string
    {
        return "{$email},Ann,Lee,ENG120,student,s,e,active,u,{$notes}";
    }

    /**
     * @return list<CsvRow>
     */
    private function readRecords(string ...$records): array
    {
        return $this->read(self::HEADER . "\r\n" . implode("\r\n", $records) . "\r\n");
    }

    /**
     * @return list<CsvRow>
     */
    private function read(string $content): array
    {
        file_put_contents($this->path, $content);

        return iterator_to_array(new EnrolmentCsvReader($this->path)->rows(), false);
    }

    /**
     * @param list<CsvRow> $rows
     * @return list<string>
     */
    private function column(array $rows, string $column): array
    {
        return array_map(static fn (CsvRow $row): string => $row->values[$column], $rows);
    }
}
