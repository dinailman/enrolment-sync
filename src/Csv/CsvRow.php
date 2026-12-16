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
     */
    private function __construct(
        public int $line,
        public array $values,
        public ?string $problem,
    ) {
    }

    /**
     * @param array<string, string> $values
     */
    public static function readable(int $line, array $values): self
    {
        return new self($line, $values, null);
    }

    public static function malformed(int $line, string $problem): self
    {
        return new self($line, [], $problem);
    }
}
