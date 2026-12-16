<?php

declare(strict_types=1);

namespace EnrolmentSync\Csv;

/**
 * The file's delimiter and where each required column is.
 */
final readonly class CsvHeader
{
    public const array COLUMNS = [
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

    private const array DELIMITERS = [',', ';', "\t"];

    /**
     * @param int $width Number of fields every record must have
     * @param array<string, int> $positions Column name => field index
     */
    private function __construct(
        public string $delimiter,
        public int $width,
        private array $positions,
    ) {
    }

    /**
     * Picks the delimiter that finds the most required columns.
     *
     * @throws CsvFileError
     */
    public static function fromLine(string $line): self
    {
        $delimiter = self::DELIMITERS[0];
        $names = [];
        $found = [];

        foreach (self::DELIMITERS as $candidate) {
            $candidateNames = array_map(
                static fn (?string $name): string => strtolower(trim((string) $name)),
                str_getcsv($line, $candidate, '"', ''),
            );
            $candidateFound = array_intersect($candidateNames, self::COLUMNS);

            if (count($candidateFound) > count($found)) {
                [$delimiter, $names, $found] = [$candidate, $candidateNames, $candidateFound];
            }
        }

        $missing = array_diff(self::COLUMNS, $found);

        if ($missing !== []) {
            throw new CsvFileError('The header is missing these columns: ' . implode(', ', $missing));
        }

        $repeated = array_unique(array_diff_key($found, array_unique($found)));

        if ($repeated !== []) {
            throw new CsvFileError('The header has these columns more than once: ' . implode(', ', $repeated));
        }

        return new self($delimiter, count($names), array_flip($found));
    }

    /**
     * @param list<string> $fields
     * @return array<string, string>
     */
    public function nameFields(array $fields): array
    {
        $values = [];

        foreach (self::COLUMNS as $column) {
            $values[$column] = $fields[$this->positions[$column]];
        }

        return $values;
    }
}
