<?php

declare(strict_types=1);

namespace EnrolmentSync\Csv;

use Generator;

/**
 * Reads an enrolment CSV one record at a time, so memory use doesn't grow with the file.
 */
final readonly class EnrolmentCsvReader
{
    /** Far longer than a real record. Stops a broken file from filling the memory. */
    private const int MAX_RECORD_BYTES = 65_536;

    private const string UTF8_BOM = "\xEF\xBB\xBF";
    private const array UTF16_BOMS = ["\xFF\xFE", "\xFE\xFF"];

    public function __construct(private string $path)
    {
    }

    /**
     * @return list<string> Every column name as written, including extra columns
     * @throws CsvFileError
     */
    public function columnNames(): array
    {
        $handle = $this->open();

        try {
            return $this->readHeader($handle)->names;
        } finally {
            fclose($handle);
        }
    }

    /**
     * File-level errors are thrown before the first row, except when reading fails part-way.
     *
     * @return Generator<int, CsvRow>
     * @throws CsvFileError
     */
    public function rows(): Generator
    {
        $handle = $this->open();
        $size = fstat($handle)['size'] ?? null;

        try {
            $header = $this->readHeader($handle);
            $number = 0;

            while (($line = $this->nextLine($handle)) !== null) {
                yield $this->readRow($handle, $header, ++$number, $line);
            }

            // After a disk error, PHP says that this is the end of the file. Believing it would make the
            // remaining rows look removed.
            if (ftell($handle) !== $size) {
                throw new CsvFileError(
                    "The file couldn't be read completely, or it changed while it was being read."
                    . ' Nothing was imported.',
                );
            }

            if ($number === 0) {
                throw new CsvFileError('The file has a header but no data rows');
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @return resource
     */
    private function open()
    {
        if (!file_exists($this->path)) {
            throw new CsvFileError("File not found: {$this->path}");
        }

        $handle = is_file($this->path) && is_readable($this->path) ? fopen($this->path, 'rb') : false;

        if ($handle === false) {
            throw new CsvFileError("File can't be read: {$this->path}");
        }

        return $handle;
    }

    /**
     * @param resource $handle
     */
    private function readHeader($handle): CsvHeader
    {
        $this->skipByteOrderMark($handle);

        return CsvHeader::fromLine($this->nextLine($handle) ?? throw new CsvFileError('The file is empty'));
    }

    /**
     * @param resource $handle
     */
    private function skipByteOrderMark($handle): void
    {
        $start = (string) fread($handle, 3);

        if (in_array(substr($start, 0, 2), self::UTF16_BOMS, true)) {
            throw new CsvFileError('The file is UTF-16. Please export it as UTF-8');
        }

        if ($start !== self::UTF8_BOM) {
            rewind($handle);
        }
    }

    /**
     * Blank lines are not records, so they are skipped and not counted.
     *
     * @param resource $handle
     */
    private function nextLine($handle): ?string
    {
        do {
            $line = $this->fetch($handle);
        } while ($line !== null && trim($line, " \r\n") === '');

        return $line;
    }

    /**
     * @param resource $handle
     */
    private function fetch($handle): ?string
    {
        // The @ hides PHP's own notice about a read error, because rows() checks for that at the end.
        $line = @fgets($handle, self::MAX_RECORD_BYTES + 1);

        return $line === false ? null : $line;
    }

    /**
     * @param resource $handle
     */
    private function readRow($handle, CsvHeader $header, int $number, string $line): CsvRow
    {
        if ($this->isCutOff($line)) {
            while ($line !== null && $this->isCutOff($line)) {
                $line = $this->fetch($handle);
            }

            return CsvRow::malformed($number, 'line is too long');
        }

        $nextLineAt = (int) ftell($handle);
        $record = $this->completeRecord($handle, $header->delimiter, $line);
        $fields = $record === null ? [] : $this->split($record, $header->delimiter);
        $asWritten = $fields;

        $fieldCountProblem = count($fields) === $header->width
            ? null
            : sprintf('expected %d fields, found %d', $header->width, count($fields));

        // Some exports end rows with extra delimiters, so empty extra fields are dropped.
        while (count($fields) > $header->width && trim($fields[array_key_last($fields)]) === '') {
            array_pop($fields);
        }

        if (count($fields) !== $header->width) {
            // The record may have swallowed the lines after it, so read those again as their own records.
            fseek($handle, $nextLineAt);

            return CsvRow::malformed(
                $number,
                $record === null ? 'a quote is not closed' : (string) $fieldCountProblem,
                $this->split($line, $header->delimiter),
            );
        }

        if (!mb_check_encoding($record, 'UTF-8')) {
            return CsvRow::malformed($number, 'not valid UTF-8', $asWritten);
        }

        if (str_contains($record, "\0")) {
            return CsvRow::malformed($number, 'contains a NUL character', $asWritten);
        }

        return CsvRow::readable($number, $header->nameFields($fields), $fieldCountProblem, $asWritten);
    }

    private function isCutOff(string $line): bool
    {
        return strlen($line) === self::MAX_RECORD_BYTES && !str_ends_with($line, "\n");
    }

    /**
     * Adds the following lines while a quoted field is still open.
     *
     * @param resource $handle
     * @return string|null Null when the quote is never properly closed
     */
    private function completeRecord($handle, string $delimiter, string $line): ?string
    {
        if (!$this->hasOpenQuote($line, $delimiter)) {
            return $line;
        }

        $record = $line;

        do {
            $next = $this->fetch($handle);

            if ($next === null || strlen($record) + strlen($next) > self::MAX_RECORD_BYTES) {
                return null;
            }

            $record .= $next;
            // Only a line with a quote in it can close the field.
        } while (!str_contains($next, '"') || $this->hasOpenQuote($record, $delimiter));

        return $this->isStrictlyQuoted($record, $delimiter) ? $record : null;
    }

    private function hasOpenQuote(string $record, string $delimiter): bool
    {
        // Inside an open quote a delimiter is just text, so adding one doesn't add a field.
        return str_contains($record, '"')
            && count($this->split($record . $delimiter, $delimiter)) === count($this->split($record, $delimiter));
    }

    /**
     * Whether every closing quote is followed by a delimiter or the end of the record.
     *
     * If not, the quote that seemed to close a field really opens one in a later record.
     */
    private function isStrictlyQuoted(string $record, string $delimiter): bool
    {
        $field = '(?: *+"(?:[^"]++|"")*+" *+|(?! *")[^' . $delimiter . '\r\n]*+)';

        return preg_match("/\\A{$field}(?:{$delimiter}{$field})*+\\r?\\n?\\z/", $record) === 1;
    }

    /**
     * @return list<string>
     */
    private function split(string $record, string $delimiter): array
    {
        return array_map(strval(...), str_getcsv(rtrim($record, "\r\n"), $delimiter, '"', ''));
    }
}
