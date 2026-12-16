<?php

declare(strict_types=1);

namespace EnrolmentSync\Csv;

/**
 * One data record, as written in the file. Values are not trimmed or validated.
 */
final readonly class CsvRow
{
    /**
     * @param int $line Data record number: 1 is the first record after the header
     * @param array<string, string> $values Keyed by CsvHeader::COLUMNS, or empty when malformed
     * @param string|null $problem Why the record can't be read, or null when it can
     * @param string|null $doubt Set when empty extra fields were dropped: the problem to report if the
     *                           values turn out invalid, because they may then be in the wrong columns
     * @param list<string> $fields Every field as written, including extra columns; may not be valid UTF-8
     */
    private function __construct(
        public int $line,
        public array $values,
        public ?string $problem,
        public ?string $doubt,
        public array $fields,
    ) {
    }

    /**
     * @param array<string, string> $values
     * @param list<string> $fields
     */
    public static function readable(int $line, array $values, ?string $doubt = null, array $fields = []): self
    {
        return new self($line, $values, null, $doubt, $fields);
    }

    /**
     * @param list<string> $fields
     */
    public static function malformed(int $line, string $problem, array $fields = []): self
    {
        return new self($line, [], $problem, null, $fields);
    }
}
